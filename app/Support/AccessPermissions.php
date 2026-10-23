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
                $permissions[$module.'.'.$action] = $label.' '.ucfirst($module);
                foreach ($items as $item) {
                    $permissions[$module.'.'.$item.'.'.$action] = $label.' '.ucfirst($module).' / '.ucfirst(str_replace('-', ' ', $item));
                }
            }
        }

        return $permissions;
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
            default => 'TICKETING',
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
            return str_starts_with($name, $module) || in_array($name, ['dashboard.view', 'use-assistant'], true)
                || ($profile === 'ACCOUNTANT' && in_array($name, ['view-financial-ledger', 'manage-financial-ledger'], true))
                || ($profile === 'TICKETING' && in_array($name, ['manage-visa-pipeline', 'override-commission'], true));
        }, ARRAY_FILTER_USE_BOTH));
    }
}
