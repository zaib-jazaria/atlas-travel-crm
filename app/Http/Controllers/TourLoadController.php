<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class TourLoadController extends Controller
{
    public function insights(Request $request, string $id): JsonResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $role = (string) $request->attributes->get('atlas.role');
        $departure = DB::table('TravelDeparture as departure')
            ->join('TravelPackage as package', function ($join): void {
                $join->on('package.id', '=', 'departure.packageId')->on('package.accountBookId', '=', 'departure.accountBookId');
            })
            ->where('departure.accountBookId', $companyId)
            ->where('package.accountBookId', $companyId)
            ->where('departure.id', $id)
            ->first(['departure.*', 'package.name as packageName', 'package.destination']);
        abort_unless($departure, 404);

        $bookings = DB::table('TravelBooking as booking')
            ->join('TravelCustomer as customer', function ($join): void {
                $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
            })
            ->where('booking.accountBookId', $companyId)
            ->where('booking.departureId', $id)
            ->when($role === 'CLERK', fn ($query) => $query->where('booking.salesUserId', $request->user()->id))
            ->get(['booking.id', 'booking.reference', 'booking.status', 'booking.travelers', 'booking.total', 'booking.financeInvoiceId', 'customer.name as customerName']);

        $confirmed = $bookings->where('status', 'CONFIRMED');
        $invoiceIds = $confirmed->pluck('financeInvoiceId')->filter()->unique()->values();
        $invoices = $invoiceIds->isEmpty() ? collect() : DB::table('CustomerInvoice as invoice')
            ->join('Customer as customer', function ($join): void {
                $join->on('customer.id', '=', 'invoice.customerId')->on('customer.accountBookId', '=', 'invoice.accountBookId');
            })
            ->where('invoice.accountBookId', $companyId)->where('customer.accountBookId', $companyId)->whereIn('invoice.id', $invoiceIds)
            ->whereNotIn('invoice.status', ['VOID', 'DRAFT'])
            ->orderBy('invoice.dueDate')->get(['invoice.id', 'invoice.number', 'invoice.date', 'invoice.dueDate', 'invoice.currency', 'invoice.exchangeRate', 'invoice.total', 'invoice.paid', 'invoice.balance', 'invoice.status', 'customer.name as customerName']);

        $permissions = $request->attributes->get('atlas.permissions', []);
        $canViewFinance = in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)
            || in_array('finance.invoices.view', $permissions, true)
            || in_array('finance.invoices.manage', $permissions, true);
        $canViewSupplierBills = in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)
            || in_array('finance.supplier-bills.view', $permissions, true)
            || in_array('finance.supplier-bills.manage', $permissions, true);
        $sheet = DB::table('TourCostSheet')->where('accountBookId', $companyId)->where('departureId', $id)->first();
        $costs = $sheet ? DB::table('TourCostComponent')->where('costSheetId', $sheet->id)->orderBy('createdAt')->get() : collect();
        $pax = (int) $confirmed->sum('travelers');
        $forecastCost = (float) $costs->sum(fn ($cost) => (float) $cost->quantity * (float) $cost->unitCostOriginal * (float) $cost->lockedFxRate * ($cost->costBasis === 'PER_PAX' ? $pax : 1));
        $supplierBills = $canViewSupplierBills ? DB::table('SupplierInvoice as bill')->where('bill.accountBookId', $companyId)->where('bill.departureId', $id)->whereNotIn('bill.status', ['VOID', 'DRAFT'])->orderBy('bill.dueDate')->get(['bill.id', 'bill.number', 'bill.date', 'bill.dueDate', 'bill.currency', 'bill.total', 'bill.paid', 'bill.balance', 'bill.status']) : collect();
        $supplierBillTotals = $supplierBills->groupBy('currency')->map(fn ($bills, $currency) => [
            'currency' => $currency,
            'total' => (float) $bills->sum('total'),
            'paid' => (float) $bills->sum('paid'),
            'balance' => (float) $bills->sum('balance'),
        ])->values();
        $rooms = DB::table('TravelRoom')->where('departureId', $id)->get(['id', 'label', 'capacity']);
        $passengers = DB::table('TravelPassenger as passenger')->join('TravelBooking as booking', 'booking.id', '=', 'passenger.bookingId')
            ->where('booking.accountBookId', $companyId)->where('booking.departureId', $id)->where('booking.status', 'CONFIRMED')
            ->when($role === 'CLERK', fn ($query) => $query->where('booking.salesUserId', $request->user()->id))
            ->get(['passenger.id', 'passenger.passportChecked', 'passenger.visaDocsChecked', 'passenger.ticketChecked', 'passenger.roomId']);
        $allotments = DB::table('TourAllotment')->where('accountBookId', $companyId)->where('departureId', $id)->where('status', 'ACTIVE')->orderBy('releaseDeadlineDate')->get(['id', 'type', 'supplierName', 'releaseDeadlineDate', 'blockedQuantity', 'releasedQuantity']);

        return response()->json([
            'departure' => ['id' => $id, 'reference' => $id, 'packageName' => $departure->packageName, 'destination' => $departure->destination, 'departureDate' => $departure->departureDate, 'returnDate' => $departure->returnDate, 'status' => $departure->status, 'minimumPax' => (int) $departure->minimumPax, 'capacity' => $departure->maximumPax === null ? null : (int) $departure->maximumPax],
            'summary' => ['confirmedBookings' => $confirmed->count(), 'confirmedPax' => $pax, 'tentativeBookings' => $bookings->whereIn('status', ['LEAD', 'QUOTED'])->count(), 'cancelledBookings' => $bookings->where('status', 'CANCELLED')->count(), 'invoiced' => $canViewFinance ? $invoices->sum(fn ($invoice): float => (float) $invoice->total * (float) $invoice->exchangeRate) : null, 'collected' => $canViewFinance ? $invoices->sum(fn ($invoice): float => (float) $invoice->paid * (float) $invoice->exchangeRate) : null, 'outstanding' => $canViewFinance ? $invoices->sum(fn ($invoice): float => (float) $invoice->balance * (float) $invoice->exchangeRate) : null, 'overdue' => $canViewFinance ? $invoices->filter(fn ($invoice) => $invoice->balance > 0 && $invoice->dueDate < now('Asia/Kuala_Lumpur')->toDateString())->sum(fn ($invoice): float => (float) $invoice->balance * (float) $invoice->exchangeRate) : null, 'forecastCost' => $canViewFinance ? ($costs->isEmpty() ? null : $forecastCost) : null, 'projectedProfit' => null, 'costingIncomplete' => $costs->isEmpty()],
            'invoices' => $canViewFinance ? $invoices : [],
            'costs' => $canViewFinance ? $costs->map(fn ($cost) => ['name' => $cost->name, 'type' => $cost->type, 'supplierName' => $cost->supplierName, 'costBasis' => $cost->costBasis, 'quantity' => $cost->quantity, 'originalCurrency' => $cost->originalCurrency, 'unitCostOriginal' => $cost->unitCostOriginal, 'lockedFxRate' => $cost->lockedFxRate, 'forecastMyr' => (float) $cost->quantity * (float) $cost->unitCostOriginal * (float) $cost->lockedFxRate * ($cost->costBasis === 'PER_PAX' ? $pax : 1), 'fxCheckedAt' => $cost->fxCheckedAt]) : [],
            'supplierBills' => $supplierBills,
            'supplierBillTotals' => $canViewSupplierBills ? $supplierBillTotals : [],
            'readiness' => ['passengersExpected' => $pax, 'passengerRecords' => $passengers->count(), 'passportChecked' => $passengers->where('passportChecked', true)->count(), 'visaChecked' => $passengers->where('visaDocsChecked', true)->count(), 'ticketsChecked' => $passengers->where('ticketChecked', true)->count(), 'roomAssigned' => $passengers->whereNotNull('roomId')->count(), 'rooms' => $rooms, 'allotments' => $allotments],
            'activity' => ['available' => false, 'message' => 'Departure event history is not recorded for all these actions yet.'],
            'canViewFinance' => $canViewFinance,
            'canViewSupplierBills' => $canViewSupplierBills,
            'refreshedAt' => now('Asia/Kuala_Lumpur')->toIso8601String(),
        ]);
    }

    public function index(Request $request): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $role = $request->attributes->get('atlas.role');
        $confirmedBookings = DB::table('TravelBooking')
            ->where('accountBookId', $companyId)
            ->where('status', 'CONFIRMED')
            ->when($role === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id))
            ->select('departureId')
            ->selectRaw('SUM(travelers) as confirmed_pax, SUM(total) as confirmed_revenue')
            ->groupBy('departureId');

        $departures = DB::table('TravelDeparture as departure')
            ->join('TravelPackage as package', function ($join) use ($companyId): void {
                $join->on('package.id', '=', 'departure.packageId')->where('package.accountBookId', '=', $companyId);
            })
            ->leftJoinSub($confirmedBookings, 'booking_totals', fn ($join) => $join->on('booking_totals.departureId', '=', 'departure.id'))
            ->leftJoin('TourCostSheet as cost_sheet', function ($join) use ($companyId): void {
                $join->on('cost_sheet.departureId', '=', 'departure.id')->where('cost_sheet.accountBookId', '=', $companyId);
            })
            ->where('departure.accountBookId', $companyId)
            ->where('departure.departureDate', '>=', now()->toDateString())
            ->whereNotIn('departure.status', ['CANCELLED', 'COMPLETED']);

        $grammar = DB::connection()->getQueryGrammar();
        $minimumPax = $grammar->wrap('departure.minimumPax');
        $maximumPax = $grammar->wrap('departure.maximumPax');
        $summary = (clone $departures)->selectRaw(
            'COUNT(*) as departure_count, '
            .'SUM(CASE WHEN COALESCE(booking_totals.confirmed_pax, 0) < '.$minimumPax.' THEN 1 ELSE 0 END) as below_minimum, '
            .'SUM(CASE WHEN cost_sheet.id IS NULL THEN 1 ELSE 0 END) as costing_required, '
            .'SUM(CASE WHEN (COALESCE('.$maximumPax.', '.$minimumPax.') - COALESCE(booking_totals.confirmed_pax, 0)) > 0 '
            .'THEN (COALESCE('.$maximumPax.', '.$minimumPax.') - COALESCE(booking_totals.confirmed_pax, 0)) ELSE 0 END) as seats_to_review',
        )->first();

        $rows = (clone $departures)
            ->select([
                'departure.id', 'departure.departureDate', 'departure.returnDate', 'departure.minimumPax',
                'departure.maximumPax', 'departure.status', 'package.name as packageName', 'package.destination',
                'cost_sheet.id as costSheetId',
            ])
            ->selectRaw('COALESCE(booking_totals.confirmed_pax, 0) as '.$grammar->wrap('confirmedPax').', COALESCE(booking_totals.confirmed_revenue, 0) as '.$grammar->wrap('confirmedRevenue'))
            ->orderBy('departure.departureDate')
            ->paginate(30)
            ->withQueryString();

        $pageRows = collect($rows->items());
        $pageDepartureIds = $pageRows->pluck('id');
        $costRows = $pageDepartureIds->isEmpty() ? collect() : DB::table('TourCostSheet as sheet')
            ->join('TourCostComponent as component', 'component.costSheetId', '=', 'sheet.id')
            ->where('sheet.accountBookId', $companyId)->whereIn('sheet.departureId', $pageDepartureIds)
            ->get(['sheet.departureId', 'component.costBasis', 'component.quantity', 'component.unitCostOriginal', 'component.lockedFxRate', 'component.currentFxRate'])
            ->groupBy('departureId');
        $allotmentDeadlines = $pageDepartureIds->isEmpty() ? collect() : DB::table('TourAllotment')
            ->where('accountBookId', $companyId)->whereIn('departureId', $pageDepartureIds)->where('status', 'ACTIVE')
            ->orderBy('releaseDeadlineDate')->get(['departureId', 'releaseDeadlineDate'])->groupBy('departureId');
        $atRiskCount = 0;
        $belowBreakEvenCount = 0;
        $marginAtRisk = 0.0;
        foreach ($pageRows as $row) {
            $fixedCost = 0.0;
            $variableCost = 0.0;
            $fxExposure = 0.0;
            foreach ($costRows->get($row->id, collect()) as $cost) {
                $baseCost = (float) $cost->quantity * (float) $cost->unitCostOriginal;
                $lockedRate = (float) $cost->lockedFxRate;
                if ($cost->costBasis === 'FIXED') {
                    $fixedCost += $baseCost * $lockedRate;
                } else {
                    $variableCost += $baseCost * $lockedRate;
                }
                if ($cost->currentFxRate !== null) {
                    $fxExposure += $baseCost * ((float) $cost->currentFxRate - $lockedRate);
                }
            }
            $pax = (int) $row->confirmedPax;
            $revenue = (float) $row->confirmedRevenue;
            $averageSell = $pax > 0 ? $revenue / $pax : null;
            $breakEven = $averageSell !== null && $averageSell > $variableCost
                ? (int) ceil($fixedCost / ($averageSell - $variableCost)) : null;
            $margin = $revenue - $fixedCost - ($variableCost * $pax);
            $row->breakEvenPax = $breakEven;
            $row->liveMargin = $costRows->has($row->id) ? $margin : null;
            $row->fxExposure = $costRows->has($row->id) ? $fxExposure : null;
            $row->releaseDeadlineDate = $allotmentDeadlines->get($row->id, collect())->first()?->releaseDeadlineDate;
            if ($breakEven !== null && $pax < $breakEven) {
                $belowBreakEvenCount++;
            }
            if ($pax < (int) $row->minimumPax || $breakEven === null || $pax < $breakEven || $margin < 0) {
                $atRiskCount++;
            }
            if ($margin < 0) {
                $marginAtRisk += abs($margin);
            }
        }

        $selectedId = $request->query('departure') ?: ($rows->first()?->id);
        $selected = null;
        if ($selectedId) {
            $departure = DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('id', $selectedId)->first();
            if ($departure) {
                $sheet = DB::table('TourCostSheet')->where('accountBookId', $companyId)->where('departureId', $departure->id)->first();
                $confirmed = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('departureId', $departure->id)->where('status', 'CONFIRMED')
                    ->selectRaw('COALESCE(SUM(travelers), 0) as pax, COALESCE(SUM(total), 0) as revenue')->first();
                $selected = [
                    'departure' => $departure,
                    'package' => DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $departure->packageId)->first(['name', 'destination']),
                    'sheet' => $sheet,
                    'components' => $sheet ? DB::table('TourCostComponent')->where('costSheetId', $sheet->id)->orderBy('createdAt')->get() : [],
                    'allotments' => DB::table('TourAllotment')->where('accountBookId', $companyId)->where('departureId', $departure->id)->orderBy('releaseDeadlineDate')->get(),
                    'supplierBills' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)
                        ? DB::table('SupplierInvoice')->where('accountBookId', $companyId)->where('status', '!=', 'VOID')->orderByDesc('date')->limit(300)->get(['id', 'number', 'currency', 'total', 'status']) : [],
                    'supplierMatches' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)
                        ? DB::table('TourSupplierBillMatch as matches')->join('SupplierInvoice as bill', function ($join): void {
                            $join->on('bill.id', '=', 'matches.supplierInvoiceId')->on('bill.accountBookId', '=', 'matches.accountBookId');
                        })
                            ->where('matches.accountBookId', $companyId)->where('bill.accountBookId', $companyId)->where('matches.departureId', $departure->id)
                            ->orderByDesc('matches.createdAt')->get(['matches.id', 'matches.componentId', 'matches.supplierInvoiceId', 'matches.amountOriginal', 'matches.fxRate', 'matches.amountMyr', 'bill.number', 'bill.currency']) : [],
                    'confirmed' => $confirmed,
                    'canManage' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
                ];
            }
        }

        return Inertia::render('Travel/TourLoad', [
            'departures' => $rows,
            'selected' => $selected,
            'summary' => [
                'departures' => (int) ($summary->departure_count ?? 0),
                'belowMinimum' => (int) ($summary->below_minimum ?? 0),
                'costingRequired' => (int) ($summary->costing_required ?? 0),
                'seatsToReview' => (int) ($summary->seats_to_review ?? 0),
                'atRisk' => $atRiskCount,
                'belowBreakEven' => $belowBreakEvenCount,
                'marginAtRisk' => $marginAtRisk,
            ],
        ]);
    }
}
