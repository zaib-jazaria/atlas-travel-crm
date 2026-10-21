<?php

namespace App\Http\Controllers;

use App\Support\AtlasResources;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        if ($module === 'hr' && in_array($resource, ['leave', 'claims'], true)) {
            $employeeIds = $rows->getCollection()->pluck('employeeId')->filter()->unique()->values();
            $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->whereIn('id', $employeeIds)
                ->get(['id', 'userId', 'managerUserId'])->keyBy('id');
            $settingsKey = $resource === 'leave' ? 'leave-approval' : 'claims-approval';
            $raw = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $settingsKey)->value('data');
            $approvalSettings = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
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
                $canDecide = match ($requiredRole) {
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
            'canDeleteIds' => $canDeleteIds,
            'attendance' => $attendance,
        ]);
    }
}
