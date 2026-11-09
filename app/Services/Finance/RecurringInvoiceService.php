<?php

namespace App\Services\Finance;

use App\Support\DocumentNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RecurringInvoiceService
{
    public function __construct(private readonly DocumentNumber $numbers, private readonly GeneralLedgerService $ledger) {}

    public function generateDue(string $companyId, string $templateId, ?CarbonImmutable $today = null): ?string
    {
        $today ??= CarbonImmutable::now('Asia/Kuala_Lumpur')->startOfDay();

        return DB::transaction(function () use ($companyId, $templateId, $today): ?string {
            if (! DB::table('AccountBook')->where('id', $companyId)->where('active', true)->exists()) {
                throw new RuntimeException('The recurring invoice agency is inactive or unavailable.');
            }
            $template = DB::table('RecurringInvoice')->where('accountBookId', $companyId)->where('id', $templateId)->lockForUpdate()->first();
            if (! $template) {
                throw new RuntimeException('Recurring invoice template was not found in this company.');
            }
            if (! $template->active || CarbonImmutable::parse($template->nextRunDate)->startOfDay()->gt($today)) {
                throw new RuntimeException('This recurring invoice is inactive or not due yet.');
            }
            $customer = DB::table('Customer')->where('accountBookId', $companyId)->where('id', $template->customerId)->where('active', true)->lockForUpdate()->first();
            if (! $customer) {
                throw new RuntimeException('The recurring template customer is unavailable.');
            }
            $templateLines = DB::table('RecurringInvoiceLine')->where('recurringId', $template->id)->orderBy('lineNo')->get();
            if ($templateLines->isEmpty()) {
                throw new RuntimeException('Add at least one line before generating an invoice.');
            }
            $date = CarbonImmutable::parse($template->nextRunDate)->startOfDay();
            if ($template->endDate && $date->gt(CarbonImmutable::parse($template->endDate)->startOfDay())) {
                DB::table('RecurringInvoice')->where('id', $template->id)->update(['active' => false, 'updatedAt' => now()]);

                return null;
            }
            $invoiceLines = [];
            $subtotalCents = 0;
            $taxCents = 0;
            foreach ($templateLines as $index => $line) {
                if ($line->itemId && ! DB::table('Item')->where('accountBookId', $companyId)->where('id', $line->itemId)->exists()) {
                    throw new RuntimeException('A recurring invoice item is no longer in this company.');
                }
                $lineSubtotal = GeneralLedgerService::quantityPriceToCents((string) $line->quantity, (string) $line->unitPrice);
                $rate = '0';
                if ($line->taxCodeId) {
                    $taxRate = DB::table('TaxCode')->where('accountBookId', $companyId)->where('id', $line->taxCodeId)->where('active', true)->value('rate');
                    if ($taxRate === null) {
                        throw new RuntimeException('A recurring invoice tax code is no longer active.');
                    }
                    $rate = (string) $taxRate;
                }
                $lineTax = GeneralLedgerService::rateOfCents($lineSubtotal, $rate);
                $subtotalCents += $lineSubtotal;
                $taxCents += $lineTax;
                $invoiceLines[] = ['id' => (string) Str::uuid(), 'itemId' => $line->itemId, 'description' => $line->description,
                    'quantity' => $line->quantity, 'unitPrice' => $line->unitPrice, 'discount' => 0,
                    'taxCodeId' => $line->taxCodeId, 'taxAmount' => GeneralLedgerService::fromCents($lineTax), 'subtotal' => GeneralLedgerService::fromCents($lineSubtotal),
                    'total' => GeneralLedgerService::fromCents($lineSubtotal + $lineTax), 'lineNo' => $index + 1];
            }
            $totalCents = $subtotalCents + $taxCents;
            $accountCodes = $taxCents > 0 ? ['1200', '4000', '2100'] : ['1200', '4000'];
            $accounts = DB::table('Account')->where('accountBookId', $companyId)->whereIn('code', $accountCodes)->where('active', true)->get()->keyBy('code');
            if (collect($accountCodes)->contains(fn ($code) => ! $accounts->has($code))) {
                throw ValidationException::withMessages(['recurring' => 'The required receivables, revenue and tax accounts are needed.']);
            }
            $invoiceId = (string) Str::uuid();
            $number = $this->numbers->next($companyId, 'INV');
            $dueDate = $date->addDays(30);
            $now = now();
            DB::table('CustomerInvoice')->insert(['id' => $invoiceId, 'accountBookId' => $companyId, 'customerId' => $customer->id,
                'number' => $number, 'externalReference' => null, 'date' => $date->toDateString(), 'dueDate' => $dueDate->toDateString(),
                'currency' => $template->currency, 'exchangeRate' => 1, 'subtotal' => GeneralLedgerService::fromCents($subtotalCents),
                'taxTotal' => GeneralLedgerService::fromCents($taxCents), 'total' => GeneralLedgerService::fromCents($totalCents), 'paid' => '0.00', 'balance' => GeneralLedgerService::fromCents($totalCents),
                'status' => 'ISSUED', 'notes' => $template->notes ?: 'Recurring invoice: '.$template->name,
                'einvoiceStatus' => 'NOT_SUBMITTED', 'createdAt' => $now, 'updatedAt' => $now]);
            foreach ($invoiceLines as $line) {
                DB::table('CustomerInvoiceLine')->insert(['invoiceId' => $invoiceId, ...$line]);
            }
            DB::table('Customer')->where('id', $customer->id)->increment('outstanding', GeneralLedgerService::fromCents($totalCents), ['updatedAt' => $now]);
            $journalLines = [['code' => '1200', 'debitCents' => $totalCents, 'creditCents' => 0], ['code' => '4000', 'debitCents' => 0, 'creditCents' => $subtotalCents]];
            if ($taxCents > 0) {
                $journalLines[] = ['code' => '2100', 'debitCents' => 0, 'creditCents' => $taxCents];
            }
            $this->ledger->post($companyId, $date->toDateString(), 'Auto-posted from recurring invoice '.$number, $number,
                array_map(fn (array $entry): array => ['accountId' => $accounts[$entry['code']]->id,
                    'debitCents' => $entry['debitCents'], 'creditCents' => $entry['creditCents'], 'description' => $number], $journalLines));
            $nextDate = $this->advance($date, $template->frequency);
            $active = ! $template->endDate || $nextDate->lte(CarbonImmutable::parse($template->endDate)->startOfDay());
            DB::table('RecurringInvoice')->where('id', $template->id)->update(['lastRunDate' => $date->toDateString(),
                'nextRunDate' => $nextDate->toDateString(), 'active' => $active, 'updatedAt' => $now]);

            return $invoiceId;
        }, 3);
    }

    public function processDue(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::now('Asia/Kuala_Lumpur')->startOfDay();
        $count = 0;
        DB::table('AccountBook')->where('active', true)->orderBy('id')->select('id')->chunk(100, function ($companies) use ($today, &$count): void {
            foreach ($companies as $company) {
                $templates = DB::table('RecurringInvoice')->where('accountBookId', $company->id)->where('active', true)
                    ->whereDate('nextRunDate', '<=', $today->toDateString())->orderBy('nextRunDate')->pluck('id');
                foreach ($templates as $templateId) {
                    try {
                        if ($this->generateDue($company->id, $templateId, $today)) {
                            $count++;
                        }
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }
            }
        });

        return $count;
    }

    private function advance(CarbonImmutable $date, string $frequency): CarbonImmutable
    {
        return match ($frequency) {
            'WEEKLY' => $date->addWeek(), 'MONTHLY' => $date->addMonthNoOverflow(),
            'QUARTERLY' => $date->addMonthsNoOverflow(3), 'YEARLY' => $date->addYearNoOverflow(),
            default => throw new RuntimeException('Unsupported recurring frequency.'),
        };
    }
}
