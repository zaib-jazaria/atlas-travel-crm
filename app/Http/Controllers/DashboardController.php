<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class DashboardController extends Controller
{
    public function __invoke(Request $request): InertiaResponse
    {
        $company = $request->attributes->get('atlas.company');
        $accountBookId = $company->id;
        $role = $request->attributes->get('atlas.role');
        $canSeeFinance = in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true);
        $canSeeHrManagement = $canSeeFinance;
        $monthStart = now()->startOfMonth();
        $nextMonth = $monthStart->copy()->addMonth();
        $today = now()->startOfDay();
        $chartStart = $monthStart->copy()->subMonths(5);
        $bookingQuery = DB::table('TravelBooking')->where('accountBookId', $accountBookId)->where('status', '<>', 'CANCELLED')
            ->when($role === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id));
        $employeeIds = DB::table('AtlasEmployee')->where('accountBookId', $accountBookId)->where('userId', $request->user()->id)->select('id');
        $confirmedPax = DB::table('TravelBooking')->select('departureId')->selectRaw('SUM(travelers) as confirmed_pax')
            ->where('accountBookId', $accountBookId)->where('status', 'CONFIRMED')
            ->when($role === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id))
            ->groupBy('departureId');
        $departures = DB::table('TravelDeparture as departure')
            ->join('TravelPackage as package', 'package.id', '=', 'departure.packageId')
            ->leftJoinSub($confirmedPax, 'pax', fn ($join) => $join->on('pax.departureId', '=', 'departure.id'))
            ->where('departure.accountBookId', $accountBookId)
            ->whereNotIn('departure.status', ['CANCELLED', 'COMPLETED'])
            ->select(['departure.id', 'departure.departureDate', 'departure.minimumPax', 'departure.maximumPax', 'departure.status',
                'package.name as packageName', 'package.destination', 'package.defaultMaxPax'])
            ->selectRaw('COALESCE(pax.confirmed_pax, 0) as confirmed_pax');
        $monthDepartures = (clone $departures)->where('departure.departureDate', '>=', $monthStart->toDateString())
            ->where('departure.departureDate', '<', $nextMonth->toDateString())->orderBy('departure.departureDate')->get();
        $upcomingDepartures = (clone $departures)->where('departure.departureDate', '>=', $today->toDateString())
            ->orderBy('departure.departureDate')->limit(8)->get();
        $upcomingDepartureCount = (clone $departures)->where('departure.departureDate', '>=', $today->toDateString())->count();
        $travelPackage = fn (object $row): array => ['id' => $row->id, 'departureDate' => (string) $row->departureDate,
            'minimumPax' => (int) $row->minimumPax, 'maximumPax' => $row->maximumPax === null ? null : (int) $row->maximumPax,
            'confirmedPax' => (int) $row->confirmed_pax, 'status' => $row->status,
            'travelPackage' => ['name' => $row->packageName, 'destination' => $row->destination, 'defaultMaxPax' => $row->defaultMaxPax]];
        $monthRows = $monthDepartures->map($travelPackage)->values();
        $upcomingRows = $upcomingDepartures->map($travelPackage)->values();
        $grammar = DB::connection()->getQueryGrammar();
        $bookingSummary = (clone $bookingQuery)->selectRaw(
            'COALESCE(SUM(CASE WHEN '.$grammar->wrap('status').' = ? AND '.$grammar->wrap('createdAt').' >= ? AND '.$grammar->wrap('createdAt').' < ? THEN '.$grammar->wrap('total').' ELSE 0 END), 0) as sales_total, '
            .'SUM(CASE WHEN '.$grammar->wrap('status').' = ? THEN 1 ELSE 0 END) as confirmed_bookings, '
            .'SUM(CASE WHEN '.$grammar->wrap('status').' = ? THEN 1 ELSE 0 END) as open_quotes, '
            .'COALESCE(SUM(CASE WHEN '.$grammar->wrap('commissionStatus').' = ? THEN '.$grammar->wrap('commissionAmount').' ELSE 0 END), 0) as pending_commission_amount, '
            .'SUM(CASE WHEN '.$grammar->wrap('commissionStatus').' = ? THEN 1 ELSE 0 END) as pending_commission_count, '
            .'SUM(CASE WHEN '.$grammar->wrap('financeSyncError').' IS NOT NULL THEN 1 ELSE 0 END) as finance_sync_errors',
            ['CONFIRMED', $monthStart, $nextMonth, 'CONFIRMED', 'QUOTED', 'PENDING', 'PENDING'],
        )->first();
        $confirmedBookings = (int) $bookingSummary->confirmed_bookings;
        $openQuotes = (int) $bookingSummary->open_quotes;
        $receivablesQuery = DB::table('CustomerInvoice')->where('accountBookId', $accountBookId)->where('balance', '>', 0)
            ->when($role === 'CLERK', function ($query) use ($bookingQuery): void {
                $query->whereIn('id', (clone $bookingQuery)->whereNotNull('financeInvoiceId')->select('financeInvoiceId'));
            })->when(! $canSeeFinance && $role !== 'CLERK', fn ($query) => $query->whereRaw('1 = 0'));
        $receivableSummary = (clone $receivablesQuery)->selectRaw(
            'COALESCE(SUM(balance), 0) as amount, COUNT(*) as count, '
            .'COALESCE(SUM(CASE WHEN '.$grammar->wrap('dueDate').' < ? THEN balance ELSE 0 END), 0) as overdue_amount, '
            .'SUM(CASE WHEN '.$grammar->wrap('dueDate').' < ? THEN 1 ELSE 0 END) as overdue_count, '
            .'SUM(CASE WHEN '.$grammar->wrap('einvoiceStatus').' IN (?, ?) THEN 1 ELSE 0 END) as pending_einvoices',
            [$today->toDateString(), $today->toDateString(), 'NOT_SUBMITTED', 'INVALID'],
        )->first();
        $costingRequired = DB::table('TravelDeparture as departure')->where('departure.accountBookId', $accountBookId)
            ->where('departure.departureDate', '>=', $today->toDateString())->whereNotIn('departure.status', ['CANCELLED', 'COMPLETED'])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('TourCostSheet as sheet')->whereColumn('sheet.departureId', 'departure.id')->where('sheet.accountBookId', $accountBookId))->count();
        $pendingCommission = $role === 'VIEWER' ? (object) ['amount' => 0, 'count' => 0] : (object) [
            'amount' => (float) $bookingSummary->pending_commission_amount,
            'count' => (int) $bookingSummary->pending_commission_count,
        ];
        $financeSyncErrors = (int) $bookingSummary->finance_sync_errors;
        $pendingEinvoices = $canSeeFinance ? (int) $receivableSummary->pending_einvoices : 0;
        $dueReminders = DB::table('TravelReminder')->where('accountBookId', $accountBookId)->where('status', 'OPEN')->where('dueAt', '<=', now())
            ->when($role === 'CLERK', fn ($query) => $query->where('assigneeId', $request->user()->id))->count();
        $belowMinimumSoon = (clone $departures)->where('departure.departureDate', '<=', $today->copy()->addDays(90)->toDateString())
            ->where('departure.departureDate', '>=', $today->toDateString())->get()->filter(fn (object $item): bool => (int) $item->confirmed_pax < (int) $item->minimumPax)->count();
        $cashflow = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $month = $monthStart->copy()->subMonths($offset);
            $cashflow[$month->format('Y-m')] = ['key' => $month->format('Y-m'), 'label' => $month->format('M'), 'revenue' => 0.0, 'collections' => 0.0];
        }
        if ($canSeeFinance) {
            $monthExpression = match (DB::connection()->getDriverName()) {
                'pgsql' => "TO_CHAR({$grammar->wrap('date')}, 'YYYY-MM')",
                'mysql', 'mariadb' => "DATE_FORMAT({$grammar->wrap('date')}, '%Y-%m')",
                'sqlite' => "strftime('%Y-%m', {$grammar->wrap('date')})",
                default => null,
            };

            if ($monthExpression !== null) {
                foreach (DB::table('CustomerInvoice')->where('accountBookId', $accountBookId)->where('status', '<>', 'VOID')
                    ->where('date', '>=', $chartStart->toDateString())->where('date', '<', $nextMonth->toDateString())
                    ->selectRaw($monthExpression.' as period, COALESCE(SUM(total), 0) as amount')->groupByRaw($monthExpression)->get() as $row) {
                    if (isset($cashflow[$row->period])) {
                        $cashflow[$row->period]['revenue'] = (float) $row->amount;
                    }
                }

                foreach (DB::table('CustomerPayment')->where('accountBookId', $accountBookId)->where('status', 'POSTED')
                    ->where('date', '>=', $chartStart->toDateString())->where('date', '<', $nextMonth->toDateString())
                    ->selectRaw($monthExpression.' as period, COALESCE(SUM(amount), 0) as amount')->groupByRaw($monthExpression)->get() as $row) {
                    if (isset($cashflow[$row->period])) {
                        $cashflow[$row->period]['collections'] = (float) $row->amount;
                    }
                }
            }
        }
        $clockedIn = DB::table('AtlasHrAttendance')->where('accountBookId', $accountBookId)->whereDate('clockIn', $today->toDateString())->whereNull('clockOut')->count();
        $leaveReviewQuery = DB::table('AtlasHrLeaveRequest')->where('accountBookId', $accountBookId)->where('status', 'PENDING')
            ->when(! $canSeeHrManagement, fn ($query) => $query->whereIn('employeeId', $employeeIds));
        $claimReviewQuery = DB::table('AtlasHrClaim')->where('accountBookId', $accountBookId)->where('status', 'PENDING')
            ->when(! $canSeeHrManagement, fn ($query) => $query->whereIn('employeeId', $employeeIds));
        $leaveToReview = $leaveReviewQuery->count();
        $claimsToReview = $claimReviewQuery->count();
        $departingTravelers = (int) $monthDepartures->sum('confirmed_pax');
        $tourSummary = ['departures' => $upcomingDepartureCount, 'belowBreakEven' => $belowMinimumSoon, 'costingRequired' => $costingRequired,
            'seatsToReview' => (int) $upcomingRows->sum(fn (array $item): int => max(0, (int) ($item['maximumPax'] ?? $item['minimumPax']) - $item['confirmedPax']))];
        $attention = [];
        if ($canSeeFinance && (int) $receivableSummary->overdue_count > 0) {
            $attention[] = ['label' => 'Overdue invoices', 'detail' => 'RM '.number_format((float) $receivableSummary->overdue_amount, 0).' requires collection', 'count' => (int) $receivableSummary->overdue_count, 'tone' => 'danger', 'href' => '/modules/finance/invoices'];
        }
        if ($canSeeFinance && $pendingEinvoices > 0) {
            $attention[] = ['label' => 'e-Invoices to review', 'detail' => 'Not submitted or invalid in Finance', 'count' => $pendingEinvoices, 'tone' => 'warning', 'href' => '/finance/myinvois'];
        }
        if ($belowMinimumSoon > 0) {
            $attention[] = ['label' => 'Departures below minimum pax', 'detail' => 'Within the next 90 days', 'count' => $belowMinimumSoon, 'tone' => 'warning', 'href' => '/modules/travel/departures'];
        }
        if ($dueReminders > 0) {
            $attention[] = ['label' => 'Operational reminders', 'detail' => 'Follow-ups, documents, payments and allotments', 'count' => $dueReminders, 'tone' => 'warning', 'href' => '/travel/reminders'];
        }
        if ((int) $pendingCommission->count > 0 && $role !== 'VIEWER') {
            $attention[] = ['label' => $role === 'CLERK' ? 'My pending commission' : 'Pending commission approval', 'detail' => 'Awaiting action', 'count' => (int) $pendingCommission->count, 'tone' => 'warning', 'href' => '/travel/commissions'];
        }
        if ($financeSyncErrors > 0 && $canSeeFinance) {
            $attention[] = ['label' => 'Finance sync errors', 'detail' => 'Bookings need invoice retry', 'count' => $financeSyncErrors, 'tone' => 'danger', 'href' => '/modules/travel/bookings'];
        }

        return Inertia::render('Dashboard', [
            'asOf' => now()->toIso8601String(),
            'departures' => $monthRows,
            'upcomingDepartures' => $upcomingRows,
            'tourLoad' => $tourSummary,
            'attention' => $attention,
            'cashflow' => $canSeeFinance ? array_values($cashflow) : null,
            'people' => $canSeeHrManagement ? [
                'activeEmployees' => DB::table('AtlasEmployee')->where('accountBookId', $accountBookId)->where('employmentStatus', 'ACTIVE')->count(),
                'peopleOnLeave' => DB::table('AtlasHrLeaveRequest as leave')
                    ->join('AtlasEmployee as employee', 'employee.id', '=', 'leave.employeeId')
                    ->where('leave.accountBookId', $accountBookId)
                    ->where('employee.accountBookId', $accountBookId)
                    ->where('employee.employmentStatus', 'ACTIVE')
                    ->where('leave.status', 'APPROVED')
                    ->whereDate('leave.startDate', '<=', $today->toDateString())
                    ->whereDate('leave.endDate', '>=', $today->toDateString())
                    ->distinct()->count('leave.employeeId'),
                'leaveToReview' => $leaveToReview,
                'claimsToReview' => $claimsToReview,
                'clockedIn' => $clockedIn,
            ] : null,
            'metrics' => [
                'confirmedSalesThisMonth' => $role === 'VIEWER' ? 0.0 : (float) $bookingSummary->sales_total,
                'confirmedSalesCount' => $role === 'VIEWER' ? 0 : (int) $bookingSummary->confirmed_bookings,
                'travellersThisMonth' => $departingTravelers,
                'departuresThisMonth' => $monthDepartures->count(),
                'openQuotes' => $openQuotes,
                'receivables' => (float) $receivableSummary->amount,
                'invoiceCount' => (int) $receivableSummary->count,
                'overdueInvoices' => (int) $receivableSummary->overdue_count,
                'overdueAmount' => (float) $receivableSummary->overdue_amount,
                'pendingCommission' => (float) $pendingCommission->amount,
                'commissionCount' => (int) $pendingCommission->count,
                'belowMinimum' => $belowMinimumSoon,
                'activeBookings' => $confirmedBookings,
                'upcomingDepartures' => $upcomingDepartureCount,
                'leaveToReview' => $leaveToReview,
                'claimsToReview' => $claimsToReview,
            ],
        ]);
    }

    public function switchCompany(Request $request): RedirectResponse
    {
        $validated = $request->validate(['company_id' => ['required', 'uuid']]);
        $user = $request->user();

        $isPrimaryCompany = $user->accountBookId === $validated['company_id'];
        $hasMembership = DB::table('AtlasCompanyMembership')
            ->where('userId', $user->id)
            ->where('accountBookId', $validated['company_id'])
            ->where('active', true)
            ->exists();
        $isActiveCompany = DB::table('AccountBook')
            ->where('id', $validated['company_id'])
            ->where('active', true)
            ->exists();

        abort_unless($isActiveCompany && ($isPrimaryCompany || $hasMembership), 403);

        $request->session()->put('atlas_account_book_id', $validated['company_id']);

        return redirect()->route('dashboard');
    }
}
