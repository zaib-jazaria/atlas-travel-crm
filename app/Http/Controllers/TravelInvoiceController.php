<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class TravelInvoiceController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $query = $this->bookings($request)
            ->join('CustomerInvoice as invoice', function (JoinClause $join): void {
                $join->on('invoice.id', '=', 'booking.financeInvoiceId')
                    ->on('invoice.accountBookId', '=', 'booking.accountBookId');
            });
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        if ($search !== '') {
            $query->where(function (Builder $filter) use ($search): void {
                foreach (['invoice.number', 'booking.reference'] as $column) {
                    $filter->orWhereLike($column, '%'.addcslashes($search, '%_\\').'%');
                }
            });
        }

        return Inertia::render('Travel/Invoices', [
            'invoices' => $query->orderByDesc('invoice.date')->orderByDesc('invoice.id')
                ->paginate(25, ['invoice.id', 'invoice.number', 'invoice.date', 'invoice.dueDate',
                    'invoice.currency', 'invoice.total', 'invoice.paid', 'invoice.balance', 'invoice.status',
                    'booking.reference as bookingReference'])->withQueryString(),
            'search' => $search,
        ]);
    }

    public function show(Request $request, string $id): InertiaResponse
    {
        return Inertia::render('Travel/Invoice', $this->invoiceData($request, $id));
    }

    public function pdf(Request $request, string $id): Response
    {
        $data = $this->invoiceData($request, $id);
        $pdf = Pdf::loadView('finance.invoice-pdf', $data)->setPaper('a4');

        return $request->boolean('download')
            ? $pdf->download('Invoice-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $data['invoice']->number).'.pdf')
            : $pdf->stream('Invoice-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $data['invoice']->number).'.pdf');
    }

    public function sharedPdf(Request $request, string $id): Response
    {
        abort_unless($request->hasValidSignature(absolute: false), 403);
        $invoice = DB::table('CustomerInvoice')->where('id', $id)->first(['accountBookId']);
        abort_unless($invoice, 404);
        $data = $this->customerFacingInvoiceData($this->invoiceDataForCompany($invoice->accountBookId, $id));
        $filename = 'Invoice-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $data['invoice']->number).'.pdf';

        $pdf = Pdf::loadView('finance.invoice-pdf', $data)->setPaper('a4');

        return $request->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);
    }

    public function sharedShow(Request $request, string $id): InertiaResponse
    {
        abort_unless($request->hasValidSignature(absolute: false), 403);
        $invoice = DB::table('CustomerInvoice')->where('id', $id)->first(['accountBookId']);
        abort_unless($invoice, 404);
        $data = $this->customerFacingInvoiceData($this->invoiceDataForCompany($invoice->accountBookId, $id));
        $profile = $data['profile'];
        $booking = $data['bookingInfo'];
        $downloadUrl = URL::temporarySignedRoute(
            'travel.invoices.shared-pdf',
            now()->addDays(30),
            ['id' => $id, 'download' => 1],
            absolute: false,
        );
        $address = array_filter([
            $profile->legalAddress1 ?? $profile->mailingAddress1 ?? null,
            $profile->legalAddress2 ?? $profile->mailingAddress2 ?? null,
            trim(implode(' ', array_filter([$profile->legalPostCode ?? $profile->mailingPostCode ?? null, $profile->legalCity ?? $profile->mailingCity ?? null]))),
            $profile->legalState ?? $profile->mailingState ?? null,
            $profile->legalCountry ?? $profile->mailingCountry ?? null,
        ]);

        return Inertia::render('Travel/PublicInvoice', [
            'company' => [
                'name' => $data['companyName'],
                'registrationNumber' => $profile->registrationNumber ?? null,
                'tourismRegistrationNo' => $profile->tourismRegistrationNo ?? null,
                'sstRegistrationNo' => $profile->sstRegistrationNo ?? null,
                'tin' => $profile->tin ?? null,
                'phone' => $profile->phonePrimary ?? null,
                'email' => $profile->email ?? null,
                'website' => $profile->website ?? null,
                'address' => array_values($address),
                'logo' => $data['logo'],
            ],
            'invoice' => $data['invoice'],
            'customer' => $data['customer'],
            'lines' => $data['lines'],
            'booking' => [
                'reference' => $booking['reference'],
                'packageName' => $booking['packageName'],
                'destination' => $booking['destination'],
                'departureDate' => $booking['departureDate'],
                'returnDate' => $booking['returnDate'],
                'travelers' => $booking['travelers'],
            ],
            'downloadUrl' => $downloadUrl,
        ]);
    }

    public function email(Request $request, string $id): RedirectResponse
    {
        $data = $this->customerFacingInvoiceData($this->invoiceData($request, $id));
        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            throw ValidationException::withMessages(['email' => 'The company mail transport is not configured for delivery.']);
        }

        $filename = 'Invoice-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $data['invoice']->number).'.pdf';
        $pdf = Pdf::loadView('finance.invoice-pdf', $data)->setPaper('a4')->output();
        $email = $validated['email'];
        $customerName = $data['customer']->name ?? 'Customer';
        $invoiceNumber = $data['invoice']->number;
        $companyName = $data['companyName'];
        try {
            Mail::raw("Dear {$customerName},\n\nPlease find invoice {$invoiceNumber} from {$companyName} attached.\n\nRegards,\n{$companyName}", function ($message) use ($email, $companyName, $invoiceNumber, $filename, $pdf): void {
                $message->to($email)->subject("Invoice {$invoiceNumber} from {$companyName}")
                    ->attachData($pdf, $filename, ['mime' => 'application/pdf']);
            });
        } catch (\Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['email' => 'Invoice could not be emailed. Check the company mail settings and recipient address.']);
        }

        return back()->with('success', "Invoice {$invoiceNumber} emailed to {$email}.");
    }

    private function bookings(Request $request): Builder
    {
        $role = $request->attributes->get('atlas.role');
        abort_unless(in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);

        return DB::table('TravelBooking as booking')
            ->where('booking.accountBookId', $request->attributes->get('atlas.company')->id)
            ->when(RecordAccess::restricted($request), fn (Builder $query) => $query->where('booking.salesUserId', $request->user()->id));
    }

    /** @return array<string, mixed> */
    private function invoiceData(Request $request, string $id): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $booking = $this->bookings($request)->where('booking.financeInvoiceId', $id)
            ->firstOrFail(['booking.id', 'booking.reference', 'booking.packageId', 'booking.departureId', 'booking.travelers']);

        return $this->invoiceDataForCompany($companyId, $id, $booking);
    }

    private function invoiceDataForCompany(string $companyId, string $id, ?object $booking = null): array
    {
        $booking ??= DB::table('TravelBooking')->where('accountBookId', $companyId)->where('financeInvoiceId', $id)
            ->first(['id', 'reference', 'packageId', 'departureId', 'travelers']);
        abort_unless($booking, 404);
        $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $id)->firstOrFail();
        $package = DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $booking->packageId)->first(['code', 'name', 'destination']);
        $departure = DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('id', $booking->departureId)->first(['departureDate', 'returnDate']);
        $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first();
        $logo = null;
        if (! empty($profile->logoData) && in_array($profile->logoMimeType ?? null, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $logo = 'data:'.$profile->logoMimeType.';base64,'.$profile->logoData;
        }

        return [
            'invoice' => $invoice,
            'customer' => DB::table('Customer')->where('accountBookId', $companyId)->where('id', $invoice->customerId)->first(['name', 'code', 'email', 'phone']),
            'lines' => DB::table('CustomerInvoiceLine')->where('invoiceId', $id)->orderBy('lineNo')
                ->where('quantity', '!=', 0)
                ->get(['description', 'quantity', 'unitPrice', 'discount', 'taxAmount', 'total']),
            'bookingInfo' => [...(array) $booking, 'packageCode' => $package?->code, 'packageName' => $package?->name,
                'destination' => $package?->destination, 'departureDate' => $departure?->departureDate, 'returnDate' => $departure?->returnDate],
            'profile' => $profile,
            'companyName' => $profile?->name ?: DB::table('AccountBook')->where('id', $companyId)->value('name'),
            'logo' => $logo,
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function customerFacingInvoiceData(array $data): array
    {
        $notes = strtolower((string) $data['invoice']->notes);
        $internalNoteMarkers = [
            'finance classification pending',
            'component split is missing',
            'configure flight/hotel components',
            'review tax treatment in finance',
            'e-invoice readiness',
        ];
        if (collect($internalNoteMarkers)->contains(fn (string $marker): bool => str_contains($notes, $marker))) {
            $data['invoice']->notes = null;
        }
        $packageName = $data['bookingInfo']['packageName'] ?: 'Travel package';
        $data['lines'] = $data['lines']->map(function (object $line) use ($packageName): object {
            if (str_contains(strtolower((string) $line->description), 'finance classification pending')) {
                $line->description = 'Travel package: '.$packageName;
            }

            return $line;
        });

        return $data;
    }
}
