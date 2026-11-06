<?php

namespace App\Http\Controllers;

use App\Support\AtlasResources;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
        $attention = trim((string) $request->query('attention', ''));

        if ($module === 'finance' && $resource === 'invoices') {
            if ($attention === 'overdue') {
                $query->where('status', '<>', 'VOID')->where('balance', '>', 0)->where('dueDate', '<', now()->toDateString());
            } elseif ($attention === 'einvoice') {
                $query->where('status', '<>', 'VOID')->where('balance', '>', 0)->whereIn('einvoiceStatus', ['NOT_SUBMITTED', 'INVALID']);
            }
        }

        if ($module === 'hr' && in_array($resource, ['leave', 'claims'], true) && $attention === 'pending') {
            $query->where('status', 'PENDING');
        }

        $attendanceFilters = ['employeeId' => '', 'date' => '', 'view' => 'today'];
        $attendanceEmployees = [];
        $attendanceView = 'today';
        $absentEmployees = [];
        $canViewPayroll = in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true);
        if ($module === 'hr' && $resource === 'attendance') {
            $attendanceScope = DB::table('AtlasEmployee')->where('accountBookId', $companyId);
            if (in_array($role, ['CLERK', 'VIEWER'], true)) {
                $attendanceScope->where('userId', $request->user()->id);
                $query->whereIn('employeeId', (clone $attendanceScope)->select('id'));
            }

            $employeeId = trim((string) $request->query('employeeId', ''));
            $attendanceView = (string) $request->query('view', 'today');
            if (! in_array($attendanceView, ['today', 'absent', 'ot-request', 'ot-form'], true)) {
                $attendanceView = 'today';
            }
            $date = trim((string) $request->query('date', now('Asia/Kuala_Lumpur')->toDateString()));
            $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1
                && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
            if ($employeeId !== '') {
                $query->whereIn('employeeId', (clone $attendanceScope)->where('id', $employeeId)->select('id'));
            }
            if ($validDate) {
                $dayStartUtc = Carbon::parse($date, 'Asia/Kuala_Lumpur')->startOfDay()->utc();
                $dayEndUtc = $dayStartUtc->copy()->addDay();
                $query->where('clockIn', '>=', $dayStartUtc)->where('clockIn', '<', $dayEndUtc);
            } else {
                $date = now('Asia/Kuala_Lumpur')->toDateString();
            }
            $attendanceFilters = ['employeeId' => $employeeId, 'date' => $date, 'view' => $attendanceView];
            $attendanceEmployees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE')
                ->when(in_array($role, ['CLERK', 'VIEWER'], true), fn ($employees) => $employees->where('userId', $request->user()->id))
                ->orderBy('fullName')->get(['id', 'fullName'])->map(fn ($employee): array => ['id' => $employee->id, 'name' => $employee->fullName])->all();

            if ($attendanceView === 'ot-request') {
                $settings = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', 'attendance-general')->value('data');
                $settings = is_string($settings) ? (json_decode($settings, true) ?: []) : (is_array($settings) ? $settings : []);
                $normalMinutes = (int) round(((float) ($settings['standardHours'] ?? 8)) * 60);
                $query->whereNotNull('clockOut')->where('status', '<>', 'REJECTED')
                    ->where(fn ($records) => $records->where('workedMinutes', '>', $normalMinutes)->orWhere('status', 'PENDING'));
            }

            if ($attendanceView === 'absent') {
                $absences = DB::table('AtlasEmployee as employee')->where('employee.accountBookId', $companyId)
                    ->where('employee.employmentStatus', 'ACTIVE')
                    ->when(in_array($role, ['CLERK', 'VIEWER'], true), fn ($employees) => $employees->where('employee.userId', $request->user()->id))
                    ->when($employeeId !== '', fn ($employees) => $employees->where('employee.id', $employeeId))
                    ->whereNotExists(function ($attendance) use ($companyId, $date): void {
                        $attendance->selectRaw('1')->from('AtlasHrAttendance as attendance')
                            ->whereColumn('attendance.employeeId', 'employee.id')
                            ->where('attendance.accountBookId', $companyId)->whereDate('attendance.clockIn', $date);
                    })
                    ->orderBy('employee.fullName')->get(['employee.id', 'employee.employeeNo', 'employee.fullName']);
                $absentEmployees = $absences->map(fn ($employee): array => ['id' => $employee->id, 'employeeNo' => $employee->employeeNo, 'name' => $employee->fullName])->all();
            }
        }

        if ($module === 'travel' && $resource === 'departures' && $attention === 'below-minimum') {
            $confirmedPax = DB::table('TravelBooking as booking')->selectRaw('COALESCE(SUM(booking.travelers), 0)')
                ->whereColumn('booking.departureId', 'departure.id')->where('booking.accountBookId', $companyId)->where('booking.status', 'CONFIRMED')
                ->when($role === 'CLERK', fn ($bookings) => $bookings->where('booking.salesUserId', $request->user()->id));
            $eligibleDepartures = DB::table('TravelDeparture as departure')->where('departure.accountBookId', $companyId)
                ->whereNotIn('departure.status', ['CANCELLED', 'COMPLETED'])
                ->whereBetween('departure.departureDate', [now()->toDateString(), now()->addDays(90)->toDateString()])
                ->whereRaw('('.$confirmedPax->toSql().') < '.DB::connection()->getQueryGrammar()->wrap('departure.minimumPax'), $confirmedPax->getBindings())
                ->select('departure.id');
            $query->whereIn('id', $eligibleDepartures);
        }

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
        if ($module === 'hr' && $resource === 'attendance') {
            $rowColumns = ['id', 'clockIn', 'clockOut', 'workedMinutes', 'status', 'mode'];
        }
        if ($module === 'hr' && in_array($resource, ['leave', 'claims'], true)) {
            $rowColumns = [...$rowColumns, 'employeeId', 'approvalStep'];
        }
        $columns = $definition['columns'];
        $query->select(array_unique($rowColumns));
        if (($module === 'travel' && in_array($resource, ['enquiries', 'packages', 'departures'], true))
            || ($module === 'hr' && in_array($resource, ['employees', 'leave', 'claims'], true))) {
            $columns = array_map(fn (string $column): string => $column === 'created_by_id' ? 'createdBy' : $column, $columns);
            $query->selectSub(
                DB::table('User')->select('name')->whereColumn('User.id', $definition['table'].'.created_by_id'),
                'createdBy',
            );
        }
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
        if ($module === 'hr' && $resource === 'attendance') {
            $columns = ['employeeName', ...$columns];
            $query->selectSub(
                DB::table('AtlasEmployee')->select('fullName')
                    ->whereColumn('AtlasEmployee.id', 'AtlasHrAttendance.employeeId')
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
        if ($module === 'hr' && $resource === 'attendance') {
            $rows->getCollection()->transform(function (object $row): object {
                $workedMinutes = $row->workedMinutes;
                if ($workedMinutes === null && $row->clockOut === null) {
                    $workedMinutes = Carbon::parse($row->clockIn)->diffInMinutes(now());
                }
                $row->workedHours = number_format(max(0, (float) $workedMinutes) / 60, 2).' hours';
                unset($row->workedMinutes);
                foreach (['clockIn', 'clockOut'] as $column) {
                    if ($row->{$column} !== null) {
                        $row->{$column} = Carbon::parse($row->{$column}, 'UTC')
                            ->timezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i:s');
                    }
                }

                return $row;
            });
        }

        $canDecideIds = [];
        $canDecideAttendanceIds = [];
        $canEditIds = [];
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
                if (($row->status ?? '') === 'PENDING' && (int) ($row->approvalStep ?? 0) === 0
                    && (in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true) || $employee->userId === $request->user()->id)) {
                    $canEditIds[] = (string) $row->id;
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
        if ($module === 'hr' && $resource === 'attendance' && in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)) {
            foreach ($rows->getCollection() as $row) {
                if (($row->status ?? '') === 'PENDING' && ! empty($row->clockOut)) {
                    $canDecideAttendanceIds[] = (string) $row->id;
                }
            }
        }

        $attendance = null;
        if ($module === 'hr' && $resource === 'attendance') {
            $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)
                ->where('userId', $request->user()->id)->where('employmentStatus', 'ACTIVE')->first(['id', 'fullName']);
            $attendance = [
                'employeeName' => $employee?->fullName,
                'canManageEmployees' => in_array($role, ['OWNER', 'ADMIN'], true),
                'open' => DB::table('AtlasHrAttendance')->where('accountBookId', $companyId)
                    ->when($employee, fn ($query) => $query->where('employeeId', $employee->id), fn ($query) => $query->whereRaw('1 = 0'))
                    ->whereNull('clockOut')->orderByDesc('clockIn')->first(['id', 'clockIn']),
            ];
        }

        $canBulkUploadLeave = $module === 'hr' && $resource === 'leave' && in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true);
        $leaveImportOptions = ['employees' => [], 'types' => []];
        if ($canBulkUploadLeave) {
            $rawPolicies = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', 'leave-policies')->value('data');
            $policySettings = is_string($rawPolicies) ? (json_decode($rawPolicies, true) ?: []) : (is_array($rawPolicies) ? $rawPolicies : []);
            $leaveImportOptions = [
                'employees' => DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE')
                    ->orderBy('fullName')->get(['fullName', 'employeeNo'])
                    ->map(fn (object $employee): string => $employee->fullName.' · '.$employee->employeeNo)->all(),
                'types' => collect($policySettings['policies'] ?? [])->filter(fn (array $policy): bool => ($policy['enabled'] ?? true) !== false)
                    ->pluck('name')->filter()->values()->all(),
            ];
        }

        $canBulkUploadClaims = $module === 'hr' && $resource === 'claims' && in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true);
        $claimImportOptions = ['employees' => [], 'categories' => [], 'mileageCategory' => null, 'customFields' => []];
        if ($canBulkUploadClaims) {
            $rawGeneral = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', 'claims-general')->value('data');
            $general = is_string($rawGeneral) ? (json_decode($rawGeneral, true) ?: []) : (is_array($rawGeneral) ? $rawGeneral : []);
            $rawCustom = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', 'claims-custom-fields')->value('data');
            $custom = is_string($rawCustom) ? (json_decode($rawCustom, true) ?: []) : (is_array($rawCustom) ? $rawCustom : []);
            $claimImportOptions = [
                'employees' => DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE')
                    ->orderBy('fullName')->get(['fullName', 'employeeNo'])
                    ->map(fn (object $employee): string => $employee->fullName.' · '.$employee->employeeNo)->all(),
                'categories' => collect($general['categories'] ?? [])->filter(fn (array $category): bool => ($category['enabled'] ?? true) !== false)
                    ->pluck('name')->filter()->values()->all(),
                'mileageCategory' => ($general['mileageEnabled'] ?? false) ? ($general['mileageCategory'] ?? null) : null,
                'customFields' => collect($custom['fields'] ?? [])->filter(fn (array $field): bool => ($field['enabled'] ?? true) !== false && ! empty($field['name']))
                    ->map(fn (array $field): array => ['name' => $field['name'], 'type' => $field['type'] ?? 'text', 'required' => (bool) ($field['required'] ?? false)])->values()->all(),
            ];
        }

        return Inertia::render('Modules/Resource', [
            'module' => $module,
            'resource' => $resource,
            'title' => $definition['label'],
            'columns' => $columns,
            'rows' => $rows,
            'search' => $search,
            'attendanceFilters' => $attendanceFilters,
            'attendanceEmployees' => $attendanceEmployees,
            'attendanceView' => $attendanceView,
            'absentEmployees' => $absentEmployees,
            'canViewPayroll' => $canViewPayroll,
            'attention' => $attention,
            'canCreateEnquiry' => $resource === 'enquiries' && $role !== 'VIEWER',
            'enquiryAssigneeEmails' => $module === 'travel' && $resource === 'enquiries' && $role !== 'VIEWER'
                ? DB::table('User')->where('active', true)
                    ->where(function ($query) use ($companyId): void {
                        $query->where('accountBookId', $companyId)
                            ->orWhereIn('id', DB::table('AtlasCompanyMembership')->where('accountBookId', $companyId)->where('active', true)->select('userId'));
                    })
                    ->when($role === 'CLERK', fn ($query) => $query->where('id', $request->user()->id))
                    ->orderBy('name')->pluck('email')->all() : [],
            'canManageBranches' => $resource === 'branches' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canManagePackages' => $resource === 'packages' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canManageDepartures' => $resource === 'departures' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canCreateTraveler' => $resource === 'travellers' && in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
            'canManageEmployees' => $module === 'hr' && $resource === 'employees' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canBulkUploadLeave' => $canBulkUploadLeave,
            'leaveImportOptions' => $leaveImportOptions,
            'canBulkUploadClaims' => $canBulkUploadClaims,
            'claimImportOptions' => $claimImportOptions,
            'employeeImportOptions' => $module === 'hr' && $resource === 'employees' && in_array($role, ['OWNER', 'ADMIN'], true) ? [
                'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderByDesc('isHeadOffice')->orderBy('name')->get(['code', 'name', 'isHeadOffice'])
                    ->map(fn (object $branch): string => $branch->code.' · '.$branch->name.($branch->isHeadOffice ? ' (HQ)' : ''))->all(),
                'managers' => DB::table('User')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->pluck('name')->all(),
                'logins' => DB::table('User')->where('accountBookId', $companyId)->where('active', true)
                    ->whereNotIn('id', DB::table('AtlasEmployee')->where('accountBookId', $companyId)->whereNotNull('userId')->select('userId'))
                    ->orderBy('name')->pluck('name')->all(),
            ] : ['branches' => [], 'managers' => [], 'logins' => []],
            'canEditTraveler' => $resource === 'travellers' && $role !== 'VIEWER',
            'canCreateBooking' => $resource === 'bookings' && $role !== 'VIEWER',
            'canManageWhatsAppLines' => $module === 'settings' && $resource === 'whatsapp' && in_array($role, ['OWNER', 'ADMIN'], true),
            'canDecideIds' => $canDecideIds,
            'canDecideAttendanceIds' => $canDecideAttendanceIds,
            'canEditIds' => $canEditIds,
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
            ->leftJoin('Customer as invoiceCustomer', function (JoinClause $join): void {
                $join->on('invoiceCustomer.id', '=', 'invoice.customerId')->on('invoiceCustomer.accountBookId', '=', 'booking.accountBookId');
            })
            ->leftJoin('User as salesperson', 'salesperson.id', '=', 'booking.salesUserId')
            ->leftJoin('User as creator', 'creator.id', '=', 'booking.created_by_id')
            ->where('booking.accountBookId', $companyId)
            ->when($role === 'CLERK', fn ($filter) => $filter->where('booking.salesUserId', $request->user()->id));

        $attention = trim((string) $request->query('attention', ''));
        if ($attention === 'sync-error') {
            $bookings->whereNotNull('booking.financeSyncError');
        }
        if ($attention === 'edit-requests') {
            $bookings->whereIn('booking.id', DB::table('AtlasBookingEditRequest')->where('accountBookId', $companyId)
                ->where('status', 'PENDING')->select('bookingId'));
        }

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
                'booking.created_by_id', 'booking.created_at', 'creator.name as createdBy',
                'booking.financeInvoiceId', 'booking.financeSyncError', 'traveler.name as travelerName', 'traveler.email as travelerEmail',
                'traveler.phone as travelerPhone', 'package.name as packageName', 'package.destination',
                'salesperson.name as salesName', 'invoice.number as invoiceNumber', 'invoice.date as invoiceDate',
                'invoice.createdAt as invoiceIssuedAt', 'invoice.dueDate as invoiceDueDate',
                'invoice.total as invoiceTotal', 'invoice.paid as invoicePaid', 'invoice.balance as invoiceBalance',
                'invoice.currency as invoiceCurrency', 'invoice.status as invoiceStatus',
                'invoiceCustomer.name as invoiceCustomerName',
            ])
            ->selectSub(
                DB::table('AtlasBookingRefund')->selectRaw('COALESCE(SUM(amount), 0)')
                    ->whereColumn('invoiceId', 'invoice.id')->whereColumn('accountBookId', 'booking.accountBookId')
                    ->where('status', 'APPROVED'),
                'invoiceRefundedAmount',
            )
            ->selectSub(
                DB::table('AtlasBookingRefundDebitNote as legacyNote')->selectRaw('COALESCE(SUM("legacyNote"."amount"), 0)')
                    ->whereColumn('legacyNote.invoiceId', 'invoice.id')->whereColumn('legacyNote.accountBookId', 'booking.accountBookId')
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('AtlasBookingRefund as linkedRefund')
                        ->whereColumn('linkedRefund.debitNoteId', 'legacyNote.id')),
                'invoiceLegacyRefundedAmount',
            )
            ->selectSub(
                DB::table('AtlasBookingRefund')->selectRaw('COALESCE(SUM(amount), 0)')
                    ->whereColumn('invoiceId', 'invoice.id')->whereColumn('accountBookId', 'booking.accountBookId')
                    ->where('status', 'PENDING'),
                'invoicePendingRefundAmount',
            )
            ->selectRaw('COALESCE('.$grammar->wrap('departure.departureDate').', '.$grammar->wrap('booking.requestedDepartureDate').') as '.$grammar->wrap('departureDate'))
            ->selectSub(
                DB::table('TravelQuoteRevision')->select('status')->whereColumn('bookingId', 'booking.id')
                    ->orderByDesc('version')->limit(1),
                'latestQuoteStatus',
            )
            ->orderByDesc('booking.createdAt')
            ->paginate(25)
            ->withQueryString();
        $paymentsByBooking = DB::table('TravelBookingPayment as payment')
            ->join('TravelBooking as booking', 'booking.id', '=', 'payment.bookingId')
            ->where('booking.accountBookId', $companyId)
            ->whereIn('payment.bookingId', $rows->getCollection()->pluck('id'))
            ->orderBy('payment.date')->orderBy('payment.createdAt')
            ->get(['payment.bookingId', 'payment.paymentNumber', 'payment.amount', 'payment.date', 'payment.method', 'payment.reference'])
            ->groupBy('bookingId');
        $advancesByBooking = DB::table('TravelUnallocatedDeposit as deposit')
            ->whereIn('deposit.bookingId', $rows->getCollection()->pluck('id'))
            ->orderBy('deposit.date')->orderBy('deposit.createdAt')
            ->get(['deposit.bookingId', 'deposit.paymentNumber', 'deposit.amount', 'deposit.date', 'deposit.method', 'deposit.reference'])
            ->groupBy('bookingId');
        $invoiceShareBaseUrl = rtrim((string) config('atlas.public_url') ?: $request->getSchemeAndHttpHost(), '/');
        $rows->through(function (object $booking) use ($invoiceShareBaseUrl, $paymentsByBooking, $advancesByBooking): object {
            $relativeUrl = $booking->financeInvoiceId
                ? URL::temporarySignedRoute('travel.invoices.shared', now()->addDays(30), ['id' => $booking->financeInvoiceId], absolute: false)
                : null;
            $booking->invoiceShareUrl = $relativeUrl ? $invoiceShareBaseUrl.$relativeUrl : null;
            $payments = ($paymentsByBooking[$booking->id] ?? collect())->map(fn ($payment) => [...(array) $payment, 'isAdvance' => false]);
            $advances = ($advancesByBooking[$booking->id] ?? collect())->map(fn ($payment) => [...(array) $payment, 'isAdvance' => true]);
            $booking->payments = $payments->concat($advances)->values();
            $advanceTotal = $advances->sum(fn ($payment) => (float) $payment['amount']);
            $receiptTotal = $payments->sum(fn ($payment) => (float) $payment['amount']);
            $booking->paymentAvailable = $booking->financeInvoiceId
                ? max(0, (float) ($booking->invoiceBalance ?? 0))
                : max(0, (float) $booking->total - $advanceTotal - $receiptTotal);

            return $booking;
        });

        return Inertia::render('Travel/Bookings', [
            'bookings' => $rows,
            'editRequests' => DB::table('AtlasBookingEditRequest as editRequest')
                ->join('TravelBooking as booking', 'booking.id', '=', 'editRequest.bookingId')
                ->leftJoin('User as requester', 'requester.id', '=', 'editRequest.requestedById')
                ->where('editRequest.accountBookId', $companyId)
                ->where('booking.accountBookId', $companyId)
                ->whereIn('editRequest.status', ['PENDING', 'APPROVED', 'REJECTED'])
                ->when($role === 'CLERK', fn ($query) => $query->where('editRequest.requestedById', $request->user()->id))
                ->orderByDesc('editRequest.created_at')->limit(100)
                ->get(['editRequest.id', 'editRequest.bookingId', 'editRequest.requestedById', 'editRequest.reason',
                    'editRequest.status', 'editRequest.decisionNote', 'editRequest.created_at',
                    'booking.reference', 'requester.name as requesterName']),
            'canApproveBookingEdits' => in_array($role, ['OWNER', 'ADMIN'], true),
            'currentUserId' => $request->user()->id,
            'search' => $search,
            'attention' => $attention,
            'summary' => [
                'quotations' => (int) ($summary->quotations ?? 0),
                'confirmed' => (int) ($summary->confirmed ?? 0),
                'invoicesWithBalance' => (int) ($summary->invoices_with_balance ?? 0),
            ],
            'canCreateBooking' => $role !== 'VIEWER',
            'canRefundBooking' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
            'canRetryInvoice' => in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
            'deliveryConfig' => [
                'emailAvailable' => ! in_array(config('mail.default'), ['log', 'array'], true),
                'whatsappAvailable' => true,
            ],
        ]);
    }
}
