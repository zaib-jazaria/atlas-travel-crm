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
            'settings' => ['company', 'branches', 'team'],
            'users' => ['users', 'roles', 'permissions'],
        ];
        foreach ($modules as $module => $items) {
            foreach (['view' => 'View', 'manage' => 'Manage'] as $action => $label) {
                $permissions[$module.'.'.$action] = $label.' '.ucfirst($module);
                foreach ($items as $item) {
                    $permissions[$module.'.'.$item.'.'.$action] = $label.' '.ucfirst($module).' / '.ucfirst(str_replace('-', ' ', $item));
                }
            }
        }

        return $permissions;
    }

    /** @return list<string> */
    public static function forProfile(string $profile): array
    {
        if (in_array($profile, ['OWNER', 'ADMIN'], true)) {
            return array_keys(self::all());
        }

        return array_keys(array_filter(self::all(), static function (string $label, string $name) use ($profile): bool {
            if ($name === 'dashboard.view' || $name === 'use-assistant') {
                return true;
            }
            if ($profile === 'ACCOUNTANT') {
                return str_starts_with($name, 'travel.') || str_starts_with($name, 'hr.') || str_starts_with($name, 'finance.')
                    || str_starts_with($name, 'marketing.') || in_array($name, ['settings.view', 'settings.company.view', 'settings.company.manage', 'view-financial-ledger', 'manage-financial-ledger', 'manage-visa-pipeline'], true);
            }
            if ($profile === 'CLERK') {
                return str_starts_with($name, 'travel.') || str_starts_with($name, 'marketing.')
                    || in_array($name, ['hr.view', 'hr.manage', 'hr.leave.view', 'hr.leave.manage', 'hr.claims.view', 'hr.claims.manage', 'hr.attendance.view', 'hr.attendance.manage', 'manage-visa-pipeline'], true);
            }

            return str_ends_with($name, '.view') && (str_starts_with($name, 'travel.') || str_starts_with($name, 'marketing.')
                || in_array($name, ['hr.view', 'hr.leave.view', 'hr.claims.view', 'hr.attendance.view'], true));
        }, ARRAY_FILTER_USE_BOTH));
    }
}
