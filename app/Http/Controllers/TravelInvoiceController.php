<?php

namespace App\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        return Pdf::loadView('finance.invoice-pdf', $data)->setPaper('a4')
            ->download('Invoice-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $data['invoice']->number).'.pdf');
    }

    private function bookings(Request $request): Builder
    {
        $role = $request->attributes->get('atlas.role');
        abort_unless(in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);

        return DB::table('TravelBooking as booking')
            ->where('booking.accountBookId', $request->attributes->get('atlas.company')->id)
            ->when($role === 'CLERK', fn (Builder $query) => $query->where('booking.salesUserId', $request->user()->id));
    }

    /** @return array<string, mixed> */
    private function invoiceData(Request $request, string $id): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $booking = $this->bookings($request)->where('booking.financeInvoiceId', $id)
            ->firstOrFail(['booking.id', 'booking.reference', 'booking.packageId', 'booking.departureId', 'booking.travelers']);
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
                ->get(['description', 'quantity', 'unitPrice', 'discount', 'taxAmount', 'total']),
            'bookingInfo' => [...(array) $booking, 'packageCode' => $package?->code, 'packageName' => $package?->name,
                'destination' => $package?->destination, 'departureDate' => $departure?->departureDate, 'returnDate' => $departure?->returnDate],
            'profile' => $profile,
            'companyName' => $profile->name ?? $request->attributes->get('atlas.company')->name,
            'logo' => $logo,
        ];
    }
}
