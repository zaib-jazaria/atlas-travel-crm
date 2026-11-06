<?php

namespace App\Support;

use App\Services\Finance\GeneralLedgerService;
use App\Services\Travel\TravelDepositAllocationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class TravelInvoiceSync
{
    public function __construct(
        private DocumentNumber $numbers,
        private GeneralLedgerService $ledger,
        private TravelDepositAllocationService $depositAllocations,
    ) {}

    /** Create one Finance invoice and its ledger entry for a confirmed booking. */
    public function sync(string $companyId, string $bookingId): void
    {
        try {
            DB::transaction(fn () => $this->create($companyId, $bookingId), 3);
        } catch (Throwable $exception) {
            report($exception);
            $message = $exception instanceof ValidationException
                ? (string) collect($exception->errors())->flatten()->first()
                : 'Finance invoice could not be posted. Ask an administrator to review the application log.';
            DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $bookingId)
                ->whereNull('financeInvoiceId')
                ->update(['financeSyncError' => Str::limit($message, 1000, ''), 'updatedAt' => now()]);
        }
    }

    private function create(string $companyId, string $bookingId): void
    {
        $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $bookingId)->lockForUpdate()->first();
        abort_unless($booking, 404);
        if ($booking->financeInvoiceId) {
            return;
        }
        if ($booking->status !== 'CONFIRMED' || ! $booking->departureId) {
            throw ValidationException::withMessages(['booking' => 'A confirmed departure is required before invoice sync.']);
        }
        $externalReference = "ATLAS-BOOKING:{$booking->reference}";
        $existing = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('externalReference', $externalReference)->first();
        if ($existing) {
            DB::table('TravelBooking')->where('id', $bookingId)->update(['financeInvoiceId' => $existing->id,
                'financeInvoiceNumber' => $existing->number, 'financeSyncError' => null, 'updatedAt' => now()]);
            $this->depositAllocations->allocateBookingAdvances($companyId, $booking->salesUserId, $bookingId);

            return;
        }
        $customer = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $booking->customerId)->first();
        $package = DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $booking->packageId)->first();
        $departure = DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('id', $booking->departureId)->first();
        abort_unless($customer && $package && $departure, 404);
        $components = DB::table('TravelPackageInvoiceComponent')->where('accountBookId', $companyId)
            ->where('packageId', $package->id)->orderBy('sortOrder')->get();
        $componentCents = $components->sum(fn ($item) => GeneralLedgerService::toCents((string) $item->unitListPrice));
        $listCents = GeneralLedgerService::toCents((string) $booking->listUnitPrice);
        if ($components->isNotEmpty() && $componentCents !== $listCents) {
            throw ValidationException::withMessages(['invoice' => 'Package flight and land components do not sum to the list price. Correct the split before issuing an invoice.']);
        }
        $financeCustomer = DB::table('Customer')->where('accountBookId', $companyId)
            ->where('externalReference', "ATLAS-TRAVELER:{$customer->id}")->first();
        if (! $financeCustomer && $customer->email) {
            $financeCustomer = DB::table('Customer')->where('accountBookId', $companyId)->where('email', $customer->email)->first();
        }
        if ($financeCustomer) {
            $financeCustomerId = $financeCustomer->id;
        } else {
            $financeCustomerId = (string) Str::uuid();
            DB::table('Customer')->insert(['id' => $financeCustomerId, 'accountBookId' => $companyId,
                'code' => 'AT-'.substr(str_replace('-', '', $booking->reference), -12),
                'externalReference' => "ATLAS-TRAVELER:{$customer->id}", 'name' => $customer->name,
                'email' => $customer->email, 'phone' => $customer->phone, 'country' => 'MY',
                'currency' => $package->currency, 'creditLimit' => 0, 'outstanding' => 0,
                'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);
        }
        $invoiceDate = now('Asia/Kuala_Lumpur')->toDateString();
        $dueDate = max($invoiceDate, Carbon::parse($departure->departureDate)->subDays(60)->toDateString());
        $fiscalYear = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('startDate', '<=', $invoiceDate)
            ->where('endDate', '>=', $invoiceDate)->where('closed', false)->first();
        $receivable = DB::table('Account')->where('accountBookId', $companyId)->where('code', '1200')->first();
        $sales = DB::table('Account')->where('accountBookId', $companyId)->where('code', '4000')->first();
        if (! $fiscalYear || ! $receivable || ! $sales) {
            throw ValidationException::withMessages(['invoice' => 'An open fiscal year and Finance accounts 1200/4000 are required for invoice posting.']);
        }
        $legacyUnitPrice = GeneralLedgerService::toCents((string) $booking->listUnitPrice)
            - GeneralLedgerService::toCents((string) $booking->discountPerTraveler);
        $passengerRows = [
            ['label' => 'Adult', 'count' => (int) ($booking->adults ?? $booking->travelers), 'price' => $booking->adultUnitPrice ?? null],
            ['label' => 'Child with bed', 'count' => (int) ($booking->childrenWithBed ?? $booking->children ?? 0), 'price' => $booking->childWithBedUnitPrice ?? null],
            ['label' => 'Child without bed', 'count' => (int) ($booking->childrenWithoutBed ?? 0), 'price' => $booking->childWithoutBedUnitPrice ?? null],
            ['label' => 'Infant', 'count' => (int) ($booking->infants ?? 0), 'price' => $booking->infantUnitPrice ?? null],
            ['label' => 'Single', 'count' => (int) ($booking->single ?? 0), 'price' => $booking->singleUnitPrice ?? null],
        ];
        foreach ($passengerRows as &$passenger) {
            $passenger['unitCents'] = $passenger['price'] === null
                ? $legacyUnitPrice
                : GeneralLedgerService::toCents((string) $passenger['price']);
        }
        unset($passenger);
        $lines = [];
        $rows = $components->isNotEmpty() ? $components->all() : [(object) ['type' => 'OTHER', 'description' => 'Travel package — classification pending', 'unitListPrice' => $booking->listUnitPrice]];
        foreach ($passengerRows as $passenger) {
            if ($passenger['count'] < 1) {
                continue;
            }
            $allocatedPassengerCents = 0;
            foreach ($rows as $index => $component) {
                $componentListCents = GeneralLedgerService::toCents((string) $component->unitListPrice);
                $componentPassengerCents = $index === count($rows) - 1
                    ? ($passenger['unitCents'] - $allocatedPassengerCents)
                    : ($listCents > 0 ? GeneralLedgerService::proportionCents($passenger['unitCents'], $componentListCents, $listCents) : 0);
                $allocatedPassengerCents += $componentPassengerCents;
                $lineTotalCents = $componentPassengerCents * $passenger['count'];
                $componentDescription = $components->isNotEmpty()
                    ? str_replace('_', ' ', $component->type).' · '.$component->description.' · '
                    : $component->description.' · ';
                $lines[] = ['description' => $passenger['label'].' · '.$componentDescription.$package->name.' · '.$booking->reference,
                    'quantity' => $passenger['count'], 'unitPrice' => GeneralLedgerService::fromCents($componentPassengerCents),
                    'discount' => '0.00', 'subtotal' => GeneralLedgerService::fromCents($lineTotalCents),
                    'subtotalCents' => $lineTotalCents];
            }
        }
        $extras = is_string($booking->extraItems) ? json_decode($booking->extraItems, true) : $booking->extraItems;
        foreach ((is_array($extras) ? $extras : []) as $item) {
            $quantity = bcmul((string) $item['quantity'], (string) ($item['perTraveler'] ? $booking->travelers : 1), 4);
            $subtotalCents = GeneralLedgerService::quantityPriceToCents($quantity, (string) $item['unitPrice']);
            $lines[] = ['description' => trim($item['name']).' · '.$package->name.' · '.$booking->reference,
                'quantity' => $quantity, 'unitPrice' => (string) $item['unitPrice'], 'discount' => 0,
                'subtotal' => GeneralLedgerService::fromCents($subtotalCents), 'subtotalCents' => $subtotalCents];
        }
        $totalCents = array_sum(array_map(fn ($line) => $line['subtotalCents'], $lines));
        if ($totalCents !== GeneralLedgerService::toCents((string) $booking->total)) {
            throw ValidationException::withMessages(['invoice' => 'Quotation total does not match invoice lines. Review the package price and extras.']);
        }
        $number = $this->numbers->next($companyId, 'INV');
        $invoiceId = (string) Str::uuid();
        $now = now();
        DB::table('CustomerInvoice')->insert(['id' => $invoiceId, 'accountBookId' => $companyId,
            'customerId' => $financeCustomerId, 'number' => $number, 'externalReference' => $externalReference,
            'date' => $invoiceDate, 'dueDate' => $dueDate, 'currency' => $package->currency,
            'exchangeRate' => 1, 'subtotal' => GeneralLedgerService::fromCents($totalCents), 'taxTotal' => '0.00', 'total' => GeneralLedgerService::fromCents($totalCents),
            'paid' => '0.00', 'balance' => GeneralLedgerService::fromCents($totalCents), 'status' => 'ISSUED',
            'notes' => "Atlas booking {$booking->reference}; departure {$departure->departureDate}. Review tax treatment and e-Invoice readiness in Finance before submission.",
            'einvoiceStatus' => 'NOT_SUBMITTED', 'createdAt' => $now, 'updatedAt' => $now]);
        foreach ($lines as $index => $line) {
            DB::table('CustomerInvoiceLine')->insert(['id' => (string) Str::uuid(), 'invoiceId' => $invoiceId,
                'description' => $line['description'], 'quantity' => $line['quantity'], 'unitPrice' => $line['unitPrice'],
                'discount' => $line['discount'], 'taxAmount' => 0, 'subtotal' => $line['subtotal'],
                'total' => $line['subtotal'], 'lineNo' => $index + 1]);
        }
        DB::table('Customer')->where('accountBookId', $companyId)->where('id', $financeCustomerId)
            ->increment('outstanding', GeneralLedgerService::fromCents($totalCents), ['updatedAt' => $now]);
        $this->ledger->post($companyId, $invoiceDate, "Auto-posted from invoice {$number}", $number, [
            ['accountId' => $receivable->id, 'debitCents' => $totalCents, 'creditCents' => 0, 'description' => "Invoice {$number}"],
            ['accountId' => $sales->id, 'debitCents' => 0, 'creditCents' => $totalCents, 'description' => "Invoice {$number}"],
        ]);
        DB::table('TravelBooking')->where('id', $bookingId)->update(['financeInvoiceId' => $invoiceId,
            'financeInvoiceNumber' => $number, 'financeSyncError' => null, 'updatedAt' => $now]);
        $this->depositAllocations->allocateBookingAdvances($companyId, $booking->salesUserId, $bookingId);
    }
}
