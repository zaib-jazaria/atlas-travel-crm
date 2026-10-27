<?php

namespace App\Http\Controllers;

use App\Support\AtlasResources;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class ResourceController extends Controller
{
    public function index(Request $request, string $module, string $resource): InertiaResponse
    {
        $definition = AtlasResources::definition($module, $resource);
        abort_unless($definition, 404);
        $role = $request->attributes->get('atlas.role');
        abort_unless(in_array($role, $definition['roles'], true), 403);

        $companyId = $request->attributes->get('atlas.company')->id;
        $query = DB::table($definition['table'])->where('accountBookId', $companyId);

        if ($role === 'CLERK') {
            if ($resource === 'enquiries') {
                $query->where('assignedToUserId', $request->user()->id);
            } elseif ($resource === 'bookings') {
                $query->where('salesUserId', $request->user()->id);
            } elseif ($resource === 'travellers') {
                $query->whereIn('id', DB::table('TravelBooking')->where('accountBookId', $companyId)->where('salesUserId', $request->user()->id)->select('customerId'));
            }
        }

        if ($module === 'hr' && in_array($role, ['CLERK', 'VIEWER'], true)) {
            $employeeScope = DB::table('AtlasEmployee')->where('accountBookId', $companyId);
            if (in_array($resource, ['leave', 'claims'], true)) {
                $employeeScope->where(fn ($filter) => $filter->where('userId', $request->user()->id)->orWhere('managerUserId', $request->user()->id));
            } else {
                $employeeScope->where('userId', $request->user()->id);
            }
            $query->whereIn('employeeId', $employeeScope->select('id'));
        }

        if ($module === 'travel' && $resource === 'bookings') {
            return $this->bookings($request, $companyId, $role);
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '' && strlen($search) <= 100 && $definition['search'] !== []) {
            $query->where(function ($filter) use ($definition, $search): void {
                foreach ($definition['search'] as $column) {
                    $filter->orWhere($column, 'ILIKE', '%'.addcslashes($search, '%_\\').'%');
                }
            });
        }

        $rowColumns = ['id', ...$definition['columns']];
        if ($module === 'hr' && in_array($resource, ['leave', 'claims'], true)) {
            $rowColumns = [...$rowColumns, 'employeeId', 'approvalStep'];
        }
        $columns = $definition['columns'];
        $query->select(array_unique($rowColumns));
        if ($module === 'hr' && in_array($resource, ['leave', 'claims'], true)) {
            $requestTable = $resource === 'leave' ? 'AtlasHrLeaveRequest' : 'AtlasHrClaim';
            $columns = ['employeeName', ...$columns];
            $query->selectSub(
                DB::table('AtlasEmployee')->select('fullName')
                    ->whereColumn('AtlasEmployee.id', $requestTable.'.employeeId')
                    ->where('AtlasEmployee.accountBookId', $companyId),
                'employeeName',
            );
        }
        if ($module === 'travel' && $resource === 'departures') {
            $columns = ['package', ...$columns];
            $query->selectSub(
                DB::table('TravelPackage')->select('code')
                    ->whereColumn('TravelPackage.id', 'TravelDeparture.packageId')
                    ->where('TravelPackage.accountBookId', $companyId),
                'package',
            );
        }
        $rows = $query
            ->orderBy($definition['order'], in_array($definition['order'], ['fullName', 'name'], true) ? 'asc' : 'desc')
            ->paginate(25)
            ->withQueryString();

        $canDecideIds = [];
        $canDeleteIds = [];
        $requiresDecisionReason = false;
        if ($module === 'hr' && in_array($resource, ['leave', 'claims'], true)) {
            $employeeIds = $rows->getCollection()->pluck('employeeId')->filter()->unique()->values();
            $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->whereIn('id', $employeeIds)
                ->get(['id', 'userId', 'managerUserId'])->keyBy('id');
            $settingsKey = $resource === 'leave' ? 'leave-approval' : 'claims-approval';
            $raw = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $settingsKey)->value('data');
            $approvalSettings = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
            $requiresDecisionReason = (bool) ($approvalSettings['requireReason'] ?? false);
            $steps = collect($approvalSettings['steps'] ?? [])->pluck('role')->filter()->values()->all();
            if (! $steps) {
                $steps = ($approvalSettings['secondApproval'] ?? false)
                    ? [($approvalSettings['approverRole'] ?? 'ADMIN'), 'OWNER']
                    : [($approvalSettings['approverRole'] ?? 'ADMIN')];
            }
            foreach ($rows->getCollection() as $row) {
                $employee = $employees->get($row->employeeId ?? '');
                if (! $employee) {
                    continue;
                }
                if ($employee->userId === $request->user()->id && in_array($row->status ?? '', ['PENDING', 'RETURNED'], true) && (int) ($row->approvalStep ?? 0) === 0) {
                    $canDeleteIds[] = (string) $row->id;
                }
                if (($row->status ?? '') !== 'PENDING' || $employee->userId === $request->user()->id) {
                    continue;
                }
                $requiredRole = $steps[(int) ($row->approvalStep ?? 0)] ?? 'ADMIN';
                $canDecide = in_array($role, ['OWNER', 'ADMIN'], true) || match ($requiredRole) {
                    'DIRECT_MANAGER' => $employee->managerUserId === $request->user()->id,
                    'OWNER' => $role === 'OWNER',
                    default => in_array($role, ['OWNER', 'ADMIN'], true),
                };
                if ($canDecide) {
                    $canDecideIds[] = (string) $row->id;
                }
            }
        }

        $attendance = null;
        if ($module === 'hr' && $resource === 'attendance') {
            $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)
                ->where('userId', $request->user()->id)->where('employmentStatus', 'ACTIVE')->first(['id', 'fullName']);
            $attendance = $employee ? [
                'employeeName' => $employee->fullName,
                'open' => DB::table('AtlasHrAttendance')->where('accountBookId', $companyId)
                    ->where('employeeId', $employee->id)->whereNull('clockOut')->orderByDesc('clockIn')->first(['id', 'clockIn']),
            ] : null;
        }

        return Inertia::render('Modules/Resource', [
            'module' => $module,
            'resource' => $resource,
            'title' => $definition['label'],
            'columns' => $columns,
            'rows' => $rows,
            'search' => $search,
            'canCreateEnquiry' => $resource === 'enquiries' && $role !== 'VIEWER',
            'canManageBranches' => $resource === 'branches' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canManagePackages' => $resource === 'packages' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canManageDepartures' => $resource === 'departures' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canCreateTraveler' => $resource === 'travellers' && in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
            'canManageEmployees' => $module === 'hr' && $resource === 'employees' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canEditTraveler' => $resource === 'travellers' && $role !== 'VIEWER',
            'canCreateBooking' => $resource === 'bookings' && $role !== 'VIEWER',
            'canManageWhatsAppLines' => $module === 'settings' && $resource === 'whatsapp' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canDecideIds' => $canDecideIds,
            'requiresDecisionReason' => $requiresDecisionReason,
            'canDeleteIds' => $canDeleteIds,
            'attendance' => $attendance,
        ]);
    }

    private function bookings(Request $request, string $companyId, string $role): InertiaResponse
    {
        $bookings = DB::table('TravelBooking as booking')
            ->join('TravelCustomer as traveler', function (JoinClause $join) use ($companyId): void {
                $join->on('traveler.id', '=', 'booking.customerId')->where('traveler.accountBookId', '=', $companyId);
            })
            ->join('TravelPackage as package', function (JoinClause $join) use ($companyId): void {
                $join->on('package.id', '=', 'booking.packageId')->where('package.accountBookId', '=', $companyId);
            })
            ->leftJoin('TravelDeparture as departure', function (JoinClause $join) use ($companyId): void {
                $join->on('departure.id', '=', 'booking.departureId')->where('departure.accountBookId', '=', $companyId);
            })
            ->leftJoin('CustomerInvoice as invoice', function (JoinClause $join): void {
                $join->on('invoice.id', '=', 'booking.financeInvoiceId')->on('invoice.accountBookId', '=', 'booking.accountBookId');
            })
            ->leftJoin('User as salesperson', 'salesperson.id', '=', 'booking.salesUserId')
            ->where('booking.accountBookId', $companyId)
            ->when($role === 'CLERK', fn ($filter) => $filter->where('booking.salesUserId', $request->user()->id));

        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        if ($search !== '') {
            $bookings->where(function ($filter) use ($search): void {
                foreach (['booking.reference', 'traveler.name', 'traveler.phone', 'package.name', 'invoice.number'] as $column) {
                    $filter->orWhere($column, 'ILIKE', '%'.addcslashes($search, '%_\\').'%');
                }
            });
        }

        $summary = (clone $bookings)->selectRaw(
            "SUM(CASE WHEN booking.status = 'QUOTED' THEN 1 ELSE 0 END) as quotations, "
            ."SUM(CASE WHEN booking.status = 'CONFIRMED' THEN 1 ELSE 0 END) as confirmed, "
            ."SUM(CASE WHEN invoice.id IS NOT NULL AND invoice.status <> 'VOID' AND invoice.balance > 0 THEN 1 ELSE 0 END) as invoices_with_balance",
        )->first();

        $grammar = DB::connection()->getQueryGrammar();
        $rows = $bookings
            ->select([
                'booking.id', 'booking.reference', 'booking.status', 'booking.travelers', 'booking.total',
                'booking.financeInvoiceId', 'booking.financeSyncError', 'traveler.name as travelerName', 'traveler.email as travelerEmail',
                'traveler.phone as travelerPhone', 'package.name as packageName', 'package.destination',
                'salesperson.name as salesName', 'invoice.number as invoiceNumber', 'invoice.dueDate as invoiceDueDate',
                'invoice.balance as invoiceBalance',
            ])
            ->selectRaw('COALESCE('.$grammar->wrap('departure.departureDate').', '.$grammar->wrap('booking.requestedDepartureDate').') as '.$grammar->wrap('departureDate'))
            ->selectSub(
                DB::table('TravelQuoteRevision')->select('status')->whereColumn('bookingId', 'booking.id')
                    ->orderByDesc('version')->limit(1),
                'latestQuoteStatus',
            )
            ->orderByDesc('booking.createdAt')
            ->paginate(25)
            ->withQueryString();
        $invoiceShareBaseUrl = rtrim((string) config('atlas.public_url') ?: $request->getSchemeAndHttpHost(), '/');
        $rows->through(function (object $booking) use ($invoiceShareBaseUrl): object {
            $relativeUrl = $booking->financeInvoiceId
                ? URL::temporarySignedRoute('travel.invoices.shared', now()->addDays(30), ['id' => $booking->financeInvoiceId], absolute: false)
                : null;
            $booking->invoiceShareUrl = $relativeUrl ? $invoiceShareBaseUrl.$relativeUrl : null;

            return $booking;
        });

        return Inertia::render('Travel/Bookings', [
            'bookings' => $rows,
            'search' => $search,
            'summary' => [
                'quotations' => (int) ($summary->quotations ?? 0),
                'confirmed' => (int) ($summary->confirmed ?? 0),
                'invoicesWithBalance' => (int) ($summary->invoices_with_balance ?? 0),
            ],
            'canCreateBooking' => $role !== 'VIEWER',
            'canRetryInvoice' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
            'deliveryConfig' => [
                'emailAvailable' => ! in_array(config('mail.default'), ['log', 'array'], true),
                'whatsappAvailable' => true,
            ],
        ]);
    }
}
