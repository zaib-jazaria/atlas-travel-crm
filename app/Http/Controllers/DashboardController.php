<?php

namespace App\Http\Controllers;

use App\Services\Travel\TicketingDashboardService;
use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class DashboardController extends Controller
{
    public function __invoke(Request $request): InertiaResponse
    {
        $company = $request->attributes->get('atlas.company');
        $accountBookId = $company->id;
        $role = $request->attributes->get('atlas.role');
        $permissions = $request->attributes->get('atlas.permissions', []);
        $hasPermission = static function (string $permission) use ($permissions): bool {
            return in_array($permission, $permissions, true)
                || (str_ends_with($permission, '.view') && in_array(substr($permission, 0, -5).'.manage', $permissions, true));
        };
        $hasAnyPermission = static function (array $candidates) use ($hasPermission): bool {
            foreach ($candidates as $permission) {
                if ($hasPermission($permission)) {
                    return true;
                }
            }

            return false;
        };
        $canViewBookings = $hasAnyPermission(['travel.view', 'travel.bookings.view']);
        $canViewDepartures = $hasAnyPermission(['travel.view', 'travel.departures.view']);
        $canViewTravel = $canViewBookings || $canViewDepartures
            || $hasAnyPermission(['travel.enquiries.view', 'travel.passengers.view', 'travel.payments.view', 'travel.tour-load.view',
                'travel.commissions.view', 'travel.reminders.view', 'travel.packages.view', 'travel.invoices.view', 'travel.travellers.view']);
        $canViewTravelPayments = $hasAnyPermission(['travel.view', 'travel.payments.view']);
        $canViewInvoices = $hasAnyPermission(['finance.view', 'finance.invoices.view']);
        $canViewReceipts = $hasAnyPermission(['finance.view', 'finance.receipts.view']);
        $canSeeFinance = $canViewInvoices || $canViewReceipts;
        $canSeeHrEmployees = $hasAnyPermission(['hr.view', 'hr.employees.view']);
        $canSeeHrLeave = $hasAnyPermission(['hr.view', 'hr.leave.view']);
        $canSeeHrClaims = $hasAnyPermission(['hr.view', 'hr.claims.view']);
        $canSeeHrAttendance = $hasAnyPermission(['hr.view', 'hr.attendance.view']);
        $canManageLeave = $hasAnyPermission(['hr.view', 'hr.leave.manage']);
        $canManageClaims = $hasAnyPermission(['hr.view', 'hr.claims.manage']);
        $canSeeHr = $canSeeHrEmployees || $canSeeHrLeave || $canSeeHrClaims || $canSeeHrAttendance;
        $canManageBookings = $hasAnyPermission(['travel.bookings.manage']);
        $canSeeTourLoad = $hasAnyPermission(['travel.tour-load.view']);
        $canSeeCommissions = $hasAnyPermission(['travel.commissions.view']);
        $canSeeReminders = $hasAnyPermission(['travel.reminders.view']);
        if (in_array($role, ['CLERK', 'TICKETING'], true) && $canViewTravel) {
            return Inertia::render('Travel/TicketingDashboard', app(TicketingDashboardService::class)->data($request));
        }
        $monthStart = now()->startOfMonth();
        $nextMonth = $monthStart->copy()->addMonth();
        $today = now()->startOfDay();
        $chartStart = $monthStart->copy()->subMonths(5);
        $bookingQuery = RecordAccess::table($request, 'TravelBooking')->where('accountBookId', $accountBookId)->where('status', '<>', 'CANCELLED')
            ->when(! $canViewBookings, fn ($query) => $query->whereRaw('1 = 0'))
            ->when($role === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id));
        $employeeIds = RecordAccess::table($request, 'AtlasEmployee')->where('accountBookId', $accountBookId)->where('userId', $request->user()->id)->select('id');
        $reviewableEmployeeIds = RecordAccess::table($request, 'AtlasEmployee')->where('accountBookId', $accountBookId)
            ->where(fn ($query) => $query->where('userId', $request->user()->id)->orWhere('managerUserId', $request->user()->id))->select('id');
        $confirmedPax = RecordAccess::table($request, 'TravelBooking')->select('departureId')->selectRaw('SUM(travelers) as confirmed_pax')
            ->where('accountBookId', $accountBookId)->where('status', 'CONFIRMED')
            ->when(! $canViewBookings && ! $canViewDepartures, fn ($query) => $query->whereRaw('1 = 0'))
            ->when($role === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id))
            ->groupBy('departureId');
        $departures = RecordAccess::scope($request, DB::table('TravelDeparture as departure'), 'TravelDeparture', 'departure')
            ->join('TravelPackage as package', function ($join): void {
                $join->on('package.id', '=', 'departure.packageId')->on('package.accountBookId', '=', 'departure.accountBookId');
            })
            ->leftJoinSub($confirmedPax, 'pax', fn ($join) => $join->on('pax.departureId', '=', 'departure.id'))
            ->where('departure.accountBookId', $accountBookId)
            ->whereNotIn('departure.status', ['CANCELLED', 'COMPLETED'])
            ->select(['departure.id', 'departure.departureDate', 'departure.minimumPax', 'departure.maximumPax', 'departure.status',
                'package.name as packageName', 'package.destination', 'package.defaultMaxPax'])
            ->selectRaw('COALESCE(pax.confirmed_pax, 0) as confirmed_pax');
        $monthDepartures = $canViewDepartures ? (clone $departures)->where('departure.departureDate', '>=', $monthStart->toDateString())
            ->where('departure.departureDate', '<', $nextMonth->toDateString())->orderBy('departure.departureDate')->get() : collect();
        $upcomingDepartures = $canViewDepartures ? (clone $departures)->where('departure.departureDate', '>=', $today->toDateString())
            ->orderBy('departure.departureDate')->limit(8)->get() : collect();
        $upcomingDepartureCount = $canViewDepartures ? (clone $departures)->where('departure.departureDate', '>=', $today->toDateString())->count() : 0;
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
        $receivablesQuery = RecordAccess::table($request, 'CustomerInvoice')->where('CustomerInvoice.accountBookId', $accountBookId)
            ->where('CustomerInvoice.balance', '>', 0)->where('CustomerInvoice.status', '<>', 'VOID')
            ->when($role === 'CLERK', function ($query) use ($bookingQuery): void {
                $query->whereIn('id', (clone $bookingQuery)->whereNotNull('financeInvoiceId')->select('financeInvoiceId'));
            })->when(! $canViewInvoices && $role !== 'CLERK', fn ($query) => $query->whereRaw('1 = 0'));
        $receivableSummary = (clone $receivablesQuery)->selectRaw(
            'COALESCE(SUM(balance), 0) as amount, COUNT(*) as count, '
            .'COALESCE(SUM(CASE WHEN '.$grammar->wrap('dueDate').' < ? THEN balance ELSE 0 END), 0) as overdue_amount, '
            .'SUM(CASE WHEN '.$grammar->wrap('dueDate').' < ? THEN 1 ELSE 0 END) as overdue_count, '
            .'SUM(CASE WHEN '.$grammar->wrap('einvoiceStatus').' IN (?, ?) THEN 1 ELSE 0 END) as pending_einvoices',
            [$today->toDateString(), $today->toDateString(), 'NOT_SUBMITTED', 'INVALID'],
        )->first();
        $costingRequired = $canSeeTourLoad ? RecordAccess::scope($request, DB::table('TravelDeparture as departure'), 'TravelDeparture', 'departure')->where('departure.accountBookId', $accountBookId)
            ->where('departure.departureDate', '>=', $today->toDateString())->whereNotIn('departure.status', ['CANCELLED', 'COMPLETED'])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('TourCostSheet as sheet')->whereColumn('sheet.departureId', 'departure.id')->where('sheet.accountBookId', $accountBookId))->count() : 0;
        $pendingCommission = ! $canSeeCommissions ? (object) ['amount' => 0, 'count' => 0] : (object) [
            'amount' => (float) $bookingSummary->pending_commission_amount,
            'count' => (int) $bookingSummary->pending_commission_count,
        ];
        $financeSyncErrors = (int) $bookingSummary->finance_sync_errors;
        $pendingEinvoices = $hasAnyPermission(['finance.view', 'finance.myinvois.view']) ? (int) $receivableSummary->pending_einvoices : 0;
        $dueReminders = $canSeeReminders ? RecordAccess::table($request, 'TravelReminder')->where('accountBookId', $accountBookId)->where('status', 'OPEN')->where('dueAt', '<=', now())
            ->when($role === 'CLERK', fn ($query) => $query->where('assigneeId', $request->user()->id))->count() : 0;
        $belowMinimumDepartures = $canViewDepartures ? (clone $departures)->where('departure.departureDate', '<=', $today->copy()->addDays(90)->toDateString())
            ->where('departure.departureDate', '>=', $today->toDateString())->get()
            ->filter(fn (object $item): bool => (int) $item->confirmed_pax < (int) $item->minimumPax)->values() : collect();
        $belowMinimumSoon = $belowMinimumDepartures->count();
        $cashflow = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $month = $monthStart->copy()->subMonths($offset);
            $cashflow[$month->format('Y-m')] = ['key' => $month->format('Y-m'), 'label' => $month->format('M'), 'revenue' => 0.0, 'collections' => 0.0];
        }
        if ($canViewInvoices && $canViewReceipts) {
            $monthExpression = match (DB::connection()->getDriverName()) {
                'pgsql' => "TO_CHAR({$grammar->wrap('date')}, 'YYYY-MM')",
                'mysql', 'mariadb' => "DATE_FORMAT({$grammar->wrap('date')}, '%Y-%m')",
                'sqlite' => "strftime('%Y-%m', {$grammar->wrap('date')})",
                default => null,
            };

            if ($monthExpression !== null) {
                foreach (RecordAccess::table($request, 'CustomerInvoice')->where('accountBookId', $accountBookId)->where('status', '<>', 'VOID')
                    ->where('date', '>=', $chartStart->toDateString())->where('date', '<', $nextMonth->toDateString())
                    ->selectRaw($monthExpression.' as period, COALESCE(SUM(total), 0) as amount')->groupByRaw($monthExpression)->get() as $row) {
                    if (isset($cashflow[$row->period])) {
                        $cashflow[$row->period]['revenue'] = (float) $row->amount;
                    }
                }

                foreach (RecordAccess::table($request, 'CustomerPayment')->where('accountBookId', $accountBookId)->where('status', 'POSTED')
                    ->where('date', '>=', $chartStart->toDateString())->where('date', '<', $nextMonth->toDateString())
                    ->selectRaw($monthExpression.' as period, COALESCE(SUM(amount), 0) as amount')->groupByRaw($monthExpression)->get() as $row) {
                    if (isset($cashflow[$row->period])) {
                        $cashflow[$row->period]['collections'] = (float) $row->amount;
                    }
                }
            }
        }
        $clockedIn = $canSeeHrAttendance ? RecordAccess::table($request, 'AtlasHrAttendance')->where('accountBookId', $accountBookId)->whereNull('clockOut')->count() : 0;
        $leaveReviewQuery = RecordAccess::table($request, 'AtlasHrLeaveRequest')->where('accountBookId', $accountBookId)->where('status', 'PENDING')
            ->when(! $canSeeHrLeave, fn ($query) => $query->whereRaw('1 = 0'))
            ->when($canSeeHrLeave && ! $canManageLeave, fn ($query) => $query->whereIn('employeeId', $reviewableEmployeeIds));
        $claimReviewQuery = RecordAccess::table($request, 'AtlasHrClaim')->where('accountBookId', $accountBookId)->where('status', 'PENDING')
            ->when(! $canSeeHrClaims, fn ($query) => $query->whereRaw('1 = 0'))
            ->when($canSeeHrClaims && ! $canManageClaims, fn ($query) => $query->whereIn('employeeId', $reviewableEmployeeIds));
        $leaveToReview = $leaveReviewQuery->count();
        $claimsToReview = $claimReviewQuery->count();
        $departingTravelers = (int) $monthDepartures->sum('confirmed_pax');
        $tourSummary = ['departures' => $upcomingDepartureCount, 'belowBreakEven' => $belowMinimumSoon, 'costingRequired' => $costingRequired,
            'seatsToReview' => (int) $upcomingRows->sum(fn (array $item): int => max(0, (int) ($item['maximumPax'] ?? $item['minimumPax']) - $item['confirmedPax']))];
        $attention = [];
        $attentionRecord = static fn (string $title, ?string $description = null, ?string $meta = null): array => [
            'title' => $title, 'description' => $description, 'meta' => $meta,
        ];
        if ($canViewBookings && in_array($role, ['OWNER', 'ADMIN'], true)) {
            $pendingEdits = DB::table('AtlasBookingEditRequest as editRequest')
                ->join('TravelBooking as booking', function ($join): void {
                    $join->on('booking.id', '=', 'editRequest.bookingId')->on('booking.accountBookId', '=', 'editRequest.accountBookId');
                })
                ->leftJoin('User as requester', 'requester.id', '=', 'editRequest.requestedById')
                ->where('editRequest.accountBookId', $accountBookId)->where('booking.accountBookId', $accountBookId)
                ->where('editRequest.status', 'PENDING');
            $pendingEditCount = (clone $pendingEdits)->count();
            if ($pendingEditCount > 0) {
                $records = (clone $pendingEdits)->orderBy('editRequest.created_at')->limit(25)
                    ->get(['booking.reference', 'requester.name as requesterName', 'editRequest.reason'])
                    ->map(fn (object $row): array => $attentionRecord($row->reference, $row->requesterName, $row->reason))->all();
                $attention[] = ['label' => 'Booking edits to review', 'detail' => 'Accepted quotations awaiting superior approval',
                    'count' => $pendingEditCount, 'tone' => 'warning', 'href' => '/modules/travel/bookings?attention=edit-requests', 'records' => $records];
            }
        }
        if ($canViewInvoices && (int) $receivableSummary->overdue_count > 0) {
            $records = RecordAccess::scope($request, DB::table('CustomerInvoice as invoice'), 'CustomerInvoice', 'invoice')->leftJoin('Customer as customer', function ($join) use ($accountBookId): void {
                $join->on('customer.id', '=', 'invoice.customerId')->where('customer.accountBookId', '=', $accountBookId);
            })->where('invoice.accountBookId', $accountBookId)->where('invoice.status', '<>', 'VOID')->where('invoice.balance', '>', 0)
                ->where('invoice.dueDate', '<', $today->toDateString())->when($role === 'CLERK', function ($query) use ($bookingQuery): void {
                    $query->whereIn('invoice.id', (clone $bookingQuery)->whereNotNull('financeInvoiceId')->select('financeInvoiceId'));
                })->orderBy('invoice.dueDate')->limit(25)->get(['invoice.number', 'invoice.dueDate', 'invoice.balance', 'customer.name as customerName'])
                ->map(fn (object $row): array => $attentionRecord($row->number, $row->customerName, 'RM '.number_format((float) $row->balance, 2).' · due '.$row->dueDate))->all();
            $attention[] = ['label' => 'Overdue invoices', 'detail' => 'RM '.number_format((float) $receivableSummary->overdue_amount, 0).' requires collection', 'count' => (int) $receivableSummary->overdue_count, 'tone' => 'danger', 'href' => '/modules/finance/invoices?attention=overdue', 'records' => $records];
        }
        if ($canSeeFinance && $pendingEinvoices > 0) {
            $records = RecordAccess::scope($request, DB::table('CustomerInvoice as invoice'), 'CustomerInvoice', 'invoice')->leftJoin('Customer as customer', function ($join) use ($accountBookId): void {
                $join->on('customer.id', '=', 'invoice.customerId')->where('customer.accountBookId', '=', $accountBookId);
            })->where('invoice.accountBookId', $accountBookId)->where('invoice.status', '<>', 'VOID')->where('invoice.balance', '>', 0)
                ->whereIn('invoice.einvoiceStatus', ['NOT_SUBMITTED', 'INVALID'])->orderByDesc('invoice.date')->limit(25)
                ->get(['invoice.number', 'invoice.date', 'invoice.einvoiceStatus', 'customer.name as customerName'])
                ->map(fn (object $row): array => $attentionRecord($row->number, $row->customerName, str_replace('_', ' ', $row->einvoiceStatus).' · '.$row->date))->all();
            $attention[] = ['label' => 'e-Invoices to review', 'detail' => 'Not submitted or invalid in Finance', 'count' => $pendingEinvoices, 'tone' => 'warning', 'href' => '/modules/finance/invoices?attention=einvoice', 'records' => $records];
        }
        if ($belowMinimumSoon > 0) {
            $records = $belowMinimumDepartures->take(25)->map(fn (object $row): array => $attentionRecord($row->packageName.' · '.$row->destination,
                'Departure '.$row->departureDate, (int) $row->confirmed_pax.' confirmed · '.$row->minimumPax.' minimum'))->all();
            $attention[] = ['label' => 'Departures below minimum pax', 'detail' => 'Within the next 90 days', 'count' => $belowMinimumSoon, 'tone' => 'warning', 'href' => '/modules/travel/departures?attention=below-minimum', 'records' => $records];
        }
        if ($dueReminders > 0) {
            $records = RecordAccess::table($request, 'TravelReminder')->where('accountBookId', $accountBookId)->where('status', 'OPEN')->where('dueAt', '<=', now())
                ->when($role === 'CLERK', fn ($query) => $query->where('assigneeId', $request->user()->id))->orderBy('dueAt')->limit(25)
                ->get(['title', 'kind', 'detail', 'dueAt'])->map(fn (object $row): array => $attentionRecord($row->title,
                    str_replace('_', ' ', $row->kind), ($row->detail ? $row->detail.' · ' : '').'Due '.$row->dueAt))->all();
            $attention[] = ['label' => 'Operational reminders', 'detail' => 'Follow-ups, documents, payments and allotments', 'count' => $dueReminders, 'tone' => 'warning', 'href' => '/travel/reminders?attention=due', 'records' => $records];
        }
        if ((int) $pendingCommission->count > 0 && $role !== 'VIEWER') {
            $records = RecordAccess::scope($request, DB::table('TravelBooking as booking'), 'TravelBooking', 'booking')->join('TravelCustomer as customer', function ($join) use ($accountBookId): void {
                $join->on('customer.id', '=', 'booking.customerId')->where('customer.accountBookId', '=', $accountBookId);
            })->where('booking.accountBookId', $accountBookId)->where('booking.status', '<>', 'CANCELLED')->where('booking.commissionStatus', 'PENDING')
                ->when($role === 'CLERK', fn ($query) => $query->where('booking.salesUserId', $request->user()->id))
                ->orderByDesc('booking.createdAt')->limit(25)->get(['booking.reference', 'booking.commissionAmount', 'customer.name as customerName'])
                ->map(fn (object $row): array => $attentionRecord($row->reference, $row->customerName, 'RM '.number_format((float) $row->commissionAmount, 2).' pending'))->all();
            $attention[] = ['label' => $role === 'CLERK' ? 'My pending commission' : 'Pending commission approval', 'detail' => 'Awaiting action', 'count' => (int) $pendingCommission->count, 'tone' => 'warning', 'href' => '/travel/commissions?attention=pending', 'records' => $records];
        }
        if ($canSeeHrLeave && $leaveToReview > 0) {
            $records = RecordAccess::scope($request, DB::table('AtlasHrLeaveRequest as leave'), 'AtlasHrLeaveRequest', 'leave')->join('AtlasEmployee as employee', function ($join) use ($accountBookId): void {
                $join->on('employee.id', '=', 'leave.employeeId')->where('employee.accountBookId', '=', $accountBookId);
            })->where('leave.accountBookId', $accountBookId)->where('leave.status', 'PENDING')
                ->when(! $canManageLeave, fn ($query) => $query->whereIn('leave.employeeId', $reviewableEmployeeIds))
                ->orderBy('leave.startDate')->limit(25)->get(['employee.fullName', 'leave.leaveType', 'leave.startDate', 'leave.endDate'])
                ->map(fn (object $row): array => $attentionRecord($row->fullName, $row->leaveType, $row->startDate.' – '.$row->endDate))->all();
            $attention[] = ['label' => 'Leave requests to review', 'detail' => 'Pending HR applications', 'count' => $leaveToReview, 'tone' => 'warning', 'href' => '/modules/hr/leave?attention=pending', 'records' => $records];
        }
        if ($canSeeHrClaims && $claimsToReview > 0) {
            $records = RecordAccess::scope($request, DB::table('AtlasHrClaim as claim'), 'AtlasHrClaim', 'claim')->join('AtlasEmployee as employee', function ($join) use ($accountBookId): void {
                $join->on('employee.id', '=', 'claim.employeeId')->where('employee.accountBookId', '=', $accountBookId);
            })->where('claim.accountBookId', $accountBookId)->where('claim.status', 'PENDING')
                ->when(! $canManageClaims, fn ($query) => $query->whereIn('claim.employeeId', $reviewableEmployeeIds))
                ->orderByDesc('claim.claimDate')->limit(25)->get(['employee.fullName', 'claim.category', 'claim.description', 'claim.amount', 'claim.claimDate'])
                ->map(fn (object $row): array => $attentionRecord($row->fullName.' · '.$row->category, $row->description, 'RM '.number_format((float) $row->amount, 2).' · '.$row->claimDate))->all();
            $attention[] = ['label' => 'Claims to review', 'detail' => 'Pending HR claims', 'count' => $claimsToReview, 'tone' => 'warning', 'href' => '/modules/hr/claims?attention=pending', 'records' => $records];
        }
        if ($financeSyncErrors > 0 && $canViewBookings) {
            $records = (clone $bookingQuery)->whereNotNull('financeSyncError')->orderByDesc('createdAt')->limit(25)
                ->get(['reference', 'financeSyncError', 'createdAt'])->map(fn (object $row): array => $attentionRecord($row->reference,
                    $row->financeSyncError, 'Booking date '.$row->createdAt))->all();
            $attention[] = ['label' => 'Finance sync errors', 'detail' => 'Bookings need invoice retry', 'count' => $financeSyncErrors, 'tone' => 'danger', 'href' => '/modules/travel/bookings?attention=sync-error', 'records' => $records];
        }

        $dashboardDetails = [
            'invoices' => $canViewInvoices ? (clone $receivablesQuery)->leftJoin('Customer as customer', function ($join) use ($accountBookId): void {
                $join->on('customer.id', '=', 'CustomerInvoice.customerId')->where('customer.accountBookId', '=', $accountBookId);
            })->orderByDesc('CustomerInvoice.dueDate')->limit(25)
                ->get(['CustomerInvoice.number', 'CustomerInvoice.dueDate', 'CustomerInvoice.balance', 'customer.name as customerName'])
                ->map(fn (object $row): array => $attentionRecord($row->number, $row->customerName, 'RM '.number_format((float) $row->balance, 2).' · due '.$row->dueDate))->all() : [],
            'bookings' => $canViewBookings ? (clone $bookingQuery)->orderByDesc('createdAt')->limit(25)->get()
                ->map(fn (object $row): array => $attentionRecord($row->reference ?? $row->id, $row->status ?? 'Booking', (int) ($row->travelers ?? 0).' travellers · RM '.number_format((float) ($row->total ?? 0), 2)))->all() : [],
            'departures' => $monthRows->map(fn (array $row): array => $attentionRecord($row['travelPackage']['name'].' · '.$row['travelPackage']['destination'],
                'Departure '.$row['departureDate'], $row['confirmedPax'].' confirmed · '.$row['minimumPax'].' minimum'))->all(),
            'upcomingDepartures' => $upcomingRows->map(fn (array $row): array => $attentionRecord($row['travelPackage']['name'].' · '.$row['travelPackage']['destination'],
                'Departure '.$row['departureDate'], $row['confirmedPax'].' confirmed · '.($row['maximumPax'] ?? $row['minimumPax']).' capacity'))->all(),
            'employees' => $canSeeHrEmployees ? RecordAccess::table($request, 'AtlasEmployee')->where('accountBookId', $accountBookId)->where('employmentStatus', 'ACTIVE')->orderBy(Schema::hasColumn('AtlasEmployee', 'fullName') ? 'fullName' : 'id')->limit(25)->get()
                ->map(fn (object $row): array => $attentionRecord($row->fullName ?? $row->employeeNo ?? $row->id, $row->department ?? null, $row->jobTitle ?? 'Active employee'))->all() : [],
            'receipts' => $canViewReceipts ? RecordAccess::table($request, 'CustomerPayment')->where('accountBookId', $accountBookId)->where('status', 'POSTED')
                ->where('date', '>=', $monthStart->toDateString())->where('date', '<', $nextMonth->toDateString())->orderByDesc('date')->limit(25)->get()
                ->map(fn (object $row): array => $attentionRecord($row->number ?? $row->id, $row->reference ?? 'Posted receipt', 'RM '.number_format((float) ($row->amount ?? 0), 2).' · '.$row->date))->all() : [],
            'leaveOnToday' => $canSeeHrLeave && Schema::hasColumn('AtlasEmployee', 'fullName') ? RecordAccess::scope($request, DB::table('AtlasHrLeaveRequest as leave'), 'AtlasHrLeaveRequest', 'leave')->join('AtlasEmployee as employee', function ($join): void {
                $join->on('employee.id', '=', 'leave.employeeId')->on('employee.accountBookId', '=', 'leave.accountBookId');
            })
                ->where('leave.accountBookId', $accountBookId)->where('employee.accountBookId', $accountBookId)->where('employee.employmentStatus', 'ACTIVE')
                ->where('leave.status', 'APPROVED')->whereDate('leave.startDate', '<=', $today->toDateString())->whereDate('leave.endDate', '>=', $today->toDateString())
                ->orderBy('employee.fullName')->limit(25)->get(['employee.fullName', 'leave.startDate', 'leave.endDate'])
                ->map(fn (object $row): array => $attentionRecord($row->fullName, 'On approved leave', $row->startDate.' – '.$row->endDate))->all() : [],
            'leave' => $canSeeHrLeave ? (clone $leaveReviewQuery)->orderBy('startDate')->limit(25)->get()
                ->map(fn (object $row): array => $attentionRecord($row->leaveType ?? 'Leave request', 'Employee ID '.$row->employeeId, ($row->startDate ?? '').' – '.($row->endDate ?? '')))->all() : [],
            'claims' => $canSeeHrClaims ? (clone $claimReviewQuery)->orderByDesc(Schema::hasColumn('AtlasHrClaim', 'claimDate') ? 'claimDate' : 'id')->limit(25)->get()
                ->map(fn (object $row): array => $attentionRecord($row->category ?? 'Claim', $row->description ?? 'Pending review', 'RM '.number_format((float) ($row->amount ?? 0), 2).' · '.($row->claimDate ?? '')))->all() : [],
            'attendance' => $canSeeHrAttendance && Schema::hasColumn('AtlasHrAttendance', 'employeeId') && Schema::hasColumn('AtlasEmployee', 'fullName') ? RecordAccess::scope($request, DB::table('AtlasHrAttendance as attendance'), 'AtlasHrAttendance', 'attendance')->join('AtlasEmployee as employee', function ($join): void {
                $join->on('employee.id', '=', 'attendance.employeeId')->on('employee.accountBookId', '=', 'attendance.accountBookId');
            })
                ->where('attendance.accountBookId', $accountBookId)->where('employee.accountBookId', $accountBookId)->whereNull('attendance.clockOut')
                ->orderBy('attendance.clockIn')->limit(25)->get(['employee.fullName', 'attendance.clockIn'])
                ->map(fn (object $row): array => $attentionRecord($row->fullName, 'Currently clocked in', (string) $row->clockIn))->all() : [],
        ];

        return Inertia::render('Dashboard', [
            'access' => [
                'travel' => $canViewTravel, 'bookings' => $canViewBookings, 'createQuotation' => $canManageBookings,
                'travelPayments' => $canViewTravelPayments,
                'departures' => $canViewDepartures, 'tourLoad' => $canSeeTourLoad,
                'commissions' => $canSeeCommissions, 'reminders' => $canSeeReminders,
                'invoices' => $canViewInvoices, 'receipts' => $canViewReceipts,
                'eInvoices' => $hasAnyPermission(['finance.view', 'finance.myinvois.view']),
                'employees' => $canSeeHrEmployees, 'leave' => $canSeeHrLeave,
                'claims' => $canSeeHrClaims, 'attendance' => $canSeeHrAttendance,
            ],
            'asOf' => now()->toIso8601String(),
            'departures' => $monthRows,
            'upcomingDepartures' => $upcomingRows,
            'tourLoad' => $tourSummary,
            'attention' => $attention,
            'dashboardDetails' => $dashboardDetails,
            'cashflow' => $canViewInvoices && $canViewReceipts ? array_values($cashflow) : null,
            'people' => $canSeeHr ? [
                'activeEmployees' => $canSeeHrEmployees ? RecordAccess::table($request, 'AtlasEmployee')->where('accountBookId', $accountBookId)->where('employmentStatus', 'ACTIVE')->count() : null,
                'peopleOnLeave' => $canSeeHrLeave ? RecordAccess::scope($request, DB::table('AtlasHrLeaveRequest as leave'), 'AtlasHrLeaveRequest', 'leave')
                    ->join('AtlasEmployee as employee', function ($join): void {
                        $join->on('employee.id', '=', 'leave.employeeId')->on('employee.accountBookId', '=', 'leave.accountBookId');
                    })
                    ->where('leave.accountBookId', $accountBookId)
                    ->where('employee.accountBookId', $accountBookId)
                    ->where('employee.employmentStatus', 'ACTIVE')
                    ->where('leave.status', 'APPROVED')
                    ->whereDate('leave.startDate', '<=', $today->toDateString())
                    ->whereDate('leave.endDate', '>=', $today->toDateString())
                    ->distinct()->count('leave.employeeId') : null,
                'leaveToReview' => $canSeeHrLeave ? $leaveToReview : null,
                'claimsToReview' => $canSeeHrClaims ? $claimsToReview : null,
                'clockedIn' => $canSeeHrAttendance ? $clockedIn : null,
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

        $hasMembership = DB::table('AtlasCompanyMembership')
            ->where('userId', $user->id)
            ->where('accountBookId', $validated['company_id'])
            ->where('active', true)
            ->exists();
        $isActiveCompany = DB::table('AccountBook')
            ->where('id', $validated['company_id'])
            ->where('active', true)
            ->exists();

        abort_unless($isActiveCompany && $hasMembership, 403);

        $request->session()->put('atlas_account_book_id', $validated['company_id']);

        return redirect()->route('dashboard');
    }
}
