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

        $summary = (clone $departures)->selectRaw(
            'COUNT(*) as departure_count, '
            .'SUM(CASE WHEN COALESCE(booking_totals.confirmed_pax, 0) < departure.minimumPax THEN 1 ELSE 0 END) as below_minimum, '
            .'SUM(CASE WHEN cost_sheet.id IS NULL THEN 1 ELSE 0 END) as costing_required, '
            .'SUM(CASE WHEN (COALESCE(departure.maximumPax, departure.minimumPax) - COALESCE(booking_totals.confirmed_pax, 0)) > 0 '
            .'THEN (COALESCE(departure.maximumPax, departure.minimumPax) - COALESCE(booking_totals.confirmed_pax, 0)) ELSE 0 END) as seats_to_review',
        )->first();

        $rows = (clone $departures)
            ->select([
                'departure.id', 'departure.departureDate', 'departure.returnDate', 'departure.minimumPax',
                'departure.maximumPax', 'departure.status', 'package.name as packageName', 'package.destination',
                'cost_sheet.id as costSheetId',
            ])
            ->selectRaw('COALESCE(booking_totals.confirmed_pax, 0) as confirmedPax, COALESCE(booking_totals.confirmed_revenue, 0) as confirmedRevenue')
            ->orderBy('departure.departureDate')
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('Travel/TourLoad', [
            'departures' => $rows,
            'summary' => [
                'departures' => (int) ($summary->departure_count ?? 0),
                'belowMinimum' => (int) ($summary->below_minimum ?? 0),
                'costingRequired' => (int) ($summary->costing_required ?? 0),
                'seatsToReview' => (int) ($summary->seats_to_review ?? 0),
            ],
        ]);
    }
}
