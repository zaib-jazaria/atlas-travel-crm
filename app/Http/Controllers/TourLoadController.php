<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class TourLoadController extends Controller
{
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
                        ? DB::table('TourSupplierBillMatch as matches')->join('SupplierInvoice as bill', 'bill.id', '=', 'matches.supplierInvoiceId')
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
