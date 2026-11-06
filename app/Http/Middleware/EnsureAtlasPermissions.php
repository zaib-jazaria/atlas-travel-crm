<?php

namespace App\Http\Middleware;

use App\Models\Permission;
use App\Models\Role;
use App\Support\AccessPermissions;
use App\Support\RecordAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAtlasPermissions
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! array_key_exists('role_id', $user->getAttributes())) {
            abort_if($user && RecordAccess::restricted($request) && ! RecordAccess::permitsRoute($request), 403);

            return $next($request);
        }
        $companyId = $request->attributes->get('atlas.company')->id;
        $role = $user->accountBookId === $companyId
            ? $user->assignedRole
            : Role::query()->where('name', AccessPermissions::roleName((string) $request->attributes->get('atlas.role')))->first();
        if ($role !== null) {
            $request->attributes->set('atlas.record_admin', in_array($role->name, ['OWNER', 'ADMIN'], true));
        }
        abort_if(RecordAccess::restricted($request) && ! RecordAccess::permitsRoute($request), 403);
        $permissions = $role?->name === 'ADMIN'
            ? Permission::query()->pluck('name')->all()
            : ($role?->permissions()->pluck('permissions.name')->all() ?? []);
        $request->attributes->set('atlas.permissions', $permissions);
        $request->attributes->set('atlas.role_label', $role?->display_name);
        $permission = $this->permission($request);
        if ($permission !== null) {
            $canManage = str_ends_with($permission, '.view') && in_array(substr($permission, 0, -5).'.manage', $permissions, true);
            abort_unless(in_array($permission, $permissions, true) || $canManage, 403);
            // Adapt granted permissions for workflow services that still accept legacy role codes.
            if ($request->is('dashboard', 'dashboard/*') && $role !== null) {
                $request->attributes->set('atlas.role', AccessPermissions::legacyRole($role->name));
            } elseif ($role !== null && ! in_array($role->name, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER'], true)) {
                $request->attributes->set('atlas.role', 'ADMIN');
            }
        }

        return $next($request);
    }

    private function permission(Request $request): ?string
    {
        // The WhatsApp Business settings controller applies its own strict owner/admin check.
        if (str_starts_with($request->path(), 'settings/whatsapp-business')) {
            return null;
        }
        if ($request->routeIs('departures.insights')) {
            return 'travel.tour-load.view';
        }

        $decisionPermission = match ($request->route()?->getName()) {
            'leave.decision' => 'hr.leave.'.AccessPermissions::decisionAction($request->input('decision')),
            'claims.decision' => 'hr.claims.'.AccessPermissions::decisionAction($request->input('decision')),
            'attendance.decision' => 'hr.attendance.'.AccessPermissions::decisionAction($request->input('decision')),
            'travel.commissions.decision' => 'travel.commissions.'.AccessPermissions::decisionAction($request->input('status')),
            'payroll.approve' => 'hr.payroll.approve',
            'finance.refunds.approve', 'finance.refunds.reject', 'assistant.proposals.approve', 'assistant.proposals.reject' => $request->route()->getName(),
            default => null,
        };
        if ($decisionPermission !== null) {
            return $decisionPermission;
        }

        $segments = $request->segments();
        $module = $segments[0] ?? '';
        if ($request->path() === 'modules/settings/team') {
            return 'users.users.view';
        }
        if ($module === 'dashboard') {
            return 'dashboard.view';
        }
        if ($module === 'modules') {
            $module = $segments[1] ?? '';
            $resource = $segments[2] ?? '';
        } else {
            $resource = $segments[1] ?? '';
        }
        if (! in_array($module, ['travel', 'finance', 'hr', 'settings', 'marketing'], true)) {
            return null;
        }
        if ($module === 'travel' && (in_array('passengers', $segments, true) || in_array('rooms', $segments, true))) {
            $resource = 'passengers';
        }
        if ($module === 'finance') {
            $resource = match ($resource) {
                'parties' => $segments[2] ?? '',
                'recurring-invoices' => 'recurring',
                'settings', 'opening-balances' => 'finance-settings',
                'accounting', 'accounts' => 'journals',
                'banks', 'bank-reconciliations', 'bank-reconciliation', 'cash-payments', 'cash-receipts', 'transfers' => 'banks',
                'payments' => in_array($segments[2] ?? '', ['supplier', 'supplier-payments'], true) ? 'supplier-payments' : 'receipts',
                default => $resource,
            };
        }
        if ($module === 'settings' && $resource === 'company-profile') {
            $resource = 'company';
        }
        $isRead = in_array($request->method(), ['GET', 'HEAD'], true)
            && (! in_array($request->route()?->getActionMethod(), ['create', 'edit'], true)
                || in_array($request->route()?->getName(), ['leave.edit', 'claims.edit'], true));
        $action = $isRead ? 'view' : 'manage';
        if ($request->isMethod('DELETE') && isset(AccessPermissions::deletableResources()[$module.'.'.$resource])) {
            $action = 'delete';
        }
        $permission = $module.'.'.$resource.'.'.$action;

        return array_key_exists($permission, AccessPermissions::all()) ? $permission : $module.'.'.$action;
    }
}
