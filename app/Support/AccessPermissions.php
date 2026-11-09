<?php

namespace App\Support;

final class AccessPermissions
{
    /** @return array<string, string> */
    public static function all(): array
    {
        $permissions = [
            'use-assistant' => 'Use Atlas Assistant', 'view-financial-ledger' => 'View financial ledger',
            'manage-financial-ledger' => 'Manage financial ledger', 'override-commission' => 'Override commission',
            'manage-visa-pipeline' => 'Manage visa pipeline', 'dashboard.view' => 'View dashboard',
        ];
        $modules = [
            'travel' => ['enquiries', 'bookings', 'payments', 'passengers', 'tour-load', 'commissions', 'reminders', 'packages', 'departures', 'whatsapp', 'travellers', 'invoices'],
            'marketing' => ['materials'],
            'hr' => ['employees', 'leave', 'claims', 'attendance', 'payroll', 'settings'],
            'finance' => ['customers', 'suppliers', 'invoices', 'receipts', 'supplier-bills', 'supplier-payments', 'adjustments', 'recurring', 'myinvois', 'journals', 'finance-settings', 'reports', 'inventory', 'orders', 'banks'],
            'settings' => ['company', 'branches'],
            'users' => ['users', 'roles', 'permissions'],
        ];
        foreach ($modules as $module => $items) {
            foreach (['view' => 'View', 'manage' => 'Manage'] as $action => $label) {
                if ($module !== 'users') {
                    $permissions[$module.'.'.$action] = $label.' '.ucfirst($module).' module';
                }
                foreach ($items as $item) {
                    $permissions[$module.'.'.$item.'.'.$action] = $label.' '.ucfirst($module).' / '.ucfirst(str_replace('-', ' ', $item));
                }
            }
        }

        $permissions['users.users.view'] = 'View user list and details';
        $permissions['users.users.manage'] = 'Add and edit users';
        foreach (self::deletableResources() as $resource => $label) {
            $permissions[$resource.'.delete'] = 'Delete '.$label;
        }

        foreach ([
            'hr.leave' => 'leave requests', 'hr.claims' => 'claims', 'hr.attendance' => 'attendance',
            'travel.commissions' => 'commissions', 'finance.refunds' => 'booking refunds',
            'assistant.proposals' => 'assistant proposals',
        ] as $resource => $label) {
            $permissions[$resource.'.approve'] = 'Approve '.$label;
            $permissions[$resource.'.reject'] = 'Reject '.$label;
        }
        $permissions['hr.payroll.approve'] = 'Approve payroll periods';
        $permissions['hr.leave.return'] = 'Return leave requests for changes';
        $permissions['hr.claims.return'] = 'Return claims for changes';

        return $permissions;
    }

    public static function decisionAction(mixed $decision): string
    {
        return match ($decision) {
            'APPROVED' => 'approve',
            'REJECTED', 'VOID' => 'reject',
            'RETURNED' => 'return',
            default => 'manage',
        };
    }

    public static function previousGrant(string $permission): ?string
    {
        $resource = substr($permission, 0, strrpos($permission, '.') ?: 0);

        return match (true) {
            str_starts_with($permission, 'assistant.proposals.') => 'use-assistant',
            str_starts_with($permission, 'finance.refunds.') => 'finance.manage',
            str_ends_with($permission, '.delete'), str_ends_with($permission, '.approve'),
            str_ends_with($permission, '.reject'), str_ends_with($permission, '.return') => $resource.'.manage',
            default => null,
        };
    }

    /** @return array<string, string> */
    public static function deletableResources(): array
    {
        return [
            'travel.enquiries' => 'enquiries',
            'travel.bookings' => 'bookings',
            'travel.passengers' => 'passengers and rooms',
            'travel.travellers' => 'travellers',
            'travel.packages' => 'packages and itinerary days',
            'travel.departures' => 'departures and tour operation records',
            'hr.leave' => 'leave requests',
            'hr.claims' => 'claims',
            'settings.branches' => 'branches',
            'finance.orders' => 'finance orders',
        ];
    }

    /** @return array<string, string> */
    public static function roles(): array
    {
        return ['TICKETING' => 'Ticketing', 'ACCOUNTANT' => 'Accountant', 'HR' => 'HR', 'ADMIN' => 'Admin'];
    }

    public static function roleName(string $name): string
    {
        return match ($name) {
            'OWNER', 'ADMIN' => 'ADMIN',
            'ACCOUNTANT' => 'ACCOUNTANT',
            'HR' => 'HR',
            'CLERK', 'TICKETING' => 'TICKETING',
            default => 'VIEWER',
        };
    }

    public static function legacyRole(string $name): string
    {
        return match ($name) {
            'ADMIN' => 'ADMIN',
            'ACCOUNTANT' => 'ACCOUNTANT',
            'TICKETING' => 'CLERK',
            default => 'VIEWER',
        };
    }

    /** @return list<string> */
    public static function forProfile(string $profile): array
    {
        if ($profile === 'ADMIN') {
            return array_keys(self::all());
        }
        $module = match ($profile) {
            'TICKETING' => 'travel.',
            'ACCOUNTANT' => 'finance.',
            'HR' => 'hr.',
            default => null,
        };
        if ($module === null) {
            return [];
        }

        return array_keys(array_filter(self::all(), static function (string $label, string $name) use ($profile, $module): bool {
            return str_starts_with($name, $module) || (in_array($name, ['dashboard.view', 'use-assistant'], true) || str_starts_with($name, 'assistant.proposals.'))
                || ($profile === 'ACCOUNTANT' && in_array($name, ['view-financial-ledger', 'manage-financial-ledger'], true))
                || ($profile === 'TICKETING' && in_array($name, ['manage-visa-pipeline', 'override-commission'], true));
        }, ARRAY_FILTER_USE_BOTH));
    }
}
