<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/** Used only by the forward migration and disposable migration tests. */
final class AgencyRoleBackfill
{
    public const ZAFIRAH_ID = '71524fa7-9e20-4762-b4e1-62f4b4bf6de5';

    public function validateLegacy(string $zafirahId): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Role backfill requires an enclosing transaction.');
        }

        $company = DB::table('AccountBook')->where('id', $zafirahId)->first();

        // Fresh database: legacy company has not been seeded yet.
        if (! $company) {
            return;
        }

        // If the legacy company exists, its identity must match exactly.
        if (
            $company->code !== 'ATLASLOCAL' ||
            $company->name !== 'Zafirah Travel & Tours Sdn Bhd'
        ) {
            throw new RuntimeException(
                'Zafirah identity does not match the audited AccountBook. Review the mapping before migration.'
            );
        }

        $users = DB::table('User')->get()->keyBy('id');

        foreach (DB::table('AtlasCompanyMembership')->get() as $membership) {
            $user = $users->get($membership->userId);

            if (
                ! $user ||
                ! DB::table('AccountBook')->where('id', $membership->accountBookId)->exists()
            ) {
                throw new RuntimeException(
                    'Membership ownership is unresolved; no automatic ownership backfill is allowed.'
                );
            }

            if ($user->accountBookId === $membership->accountBookId && $user->role_id !== null) {
                if (! DB::table('roles')->where('id', $user->role_id)->exists()) {
                    throw new RuntimeException('A legacy assigned role is missing.');
                }
            } else {
                $this->canonicalRole($membership->role);
            }
        }

        foreach ($users as $user) {
            if (
                $user->active &&
                $user->accountBookId !== null &&
                ! DB::table('AtlasCompanyMembership')
                    ->where('accountBookId', $user->accountBookId)
                    ->where('userId', $user->id)
                    ->exists()
            ) {
                throw new RuntimeException(
                    'An active identity has no primary membership. Review it before removing legacy authorization.'
                );
            }
        }
    }

    public function run(string $zafirahId): void
    {
        $this->validateLegacy($zafirahId);

        // Fresh database: no legacy company means no legacy data to backfill.
        if (! DB::table('AccountBook')->where('id', $zafirahId)->exists()) {
            return;
        }

        $roles = DB::table('roles')->orderBy('id')->get();
        $permissions = DB::table('permissions')->orderBy('id')->get();
        $links = DB::table('permission_role')->get();
        $users = DB::table('User')->get()->keyBy('id');

        $maps = [];

        foreach (DB::table('AccountBook')->orderBy('id')->pluck('id') as $companyId) {
            $roleMap = [];
            $permissionMap = [];

            foreach ($permissions as $permission) {
                $values = [...(array) $permission, 'accountBookId' => $companyId];
                unset($values['id']);

                if ($companyId === $zafirahId) {
                    DB::table('permissions')
                        ->where('id', $permission->id)
                        ->update(['accountBookId' => $companyId]);

                    $permissionMap[$permission->id] = $permission->id;
                } else {
                    $permissionMap[$permission->id] = DB::table('permissions')->insertGetId($values);
                }
            }

            foreach ($roles as $role) {
                $values = [...(array) $role, 'accountBookId' => $companyId];
                unset($values['id']);

                if ($companyId === $zafirahId) {
                    DB::table('roles')
                        ->where('id', $role->id)
                        ->update(['accountBookId' => $companyId]);

                    $roleMap[$role->id] = $role->id;
                } else {
                    $roleMap[$role->id] = DB::table('roles')->insertGetId($values);
                }
            }

            foreach ($links as $link) {
                if ($companyId === $zafirahId) {
                    DB::table('permission_role')
                        ->where('role_id', $link->role_id)
                        ->where('permission_id', $link->permission_id)
                        ->update(['accountBookId' => $companyId]);
                } else {
                    DB::table('permission_role')->insert([
                        ...((array) $link),
                        'accountBookId' => $companyId,
                        'role_id' => $roleMap[$link->role_id],
                        'permission_id' => $permissionMap[$link->permission_id],
                    ]);
                }
            }

            $maps[$companyId] = $roleMap;
        }

        foreach (DB::table('AtlasCompanyMembership')->orderBy('id')->get() as $membership) {
            $user = $users->get($membership->userId);

            $roleId = $user->accountBookId === $membership->accountBookId && $user->role_id !== null
                ? ($maps[$membership->accountBookId][$user->role_id] ?? null)
                : DB::table('roles')
                    ->where('accountBookId', $membership->accountBookId)
                    ->where('name', $this->canonicalRole($membership->role))
                    ->value('id');

            if ($roleId === null) {
                $name = $this->canonicalRole($membership->role);

                // A missing legacy profile grants nothing.
                $roleId = DB::table('roles')->insertGetId([
                    'accountBookId' => $membership->accountBookId,
                    'name' => $name,
                    'display_name' => ucfirst(strtolower($name)),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('AtlasCompanyMembership')
                ->where('id', $membership->id)
                ->update(['role_id' => $roleId]);
        }
    }

    private function canonicalRole(string $role): string
    {
        return match ($role) {
            'OWNER', 'ADMIN' => 'ADMIN',
            'CLERK', 'TICKETING' => 'TICKETING',
            'ACCOUNTANT' => 'ACCOUNTANT',
            'HR' => 'HR',
            'VIEWER' => 'VIEWER',
            default => throw new RuntimeException(
                'An unknown membership role requires explicit mapping.'
            ),
        };
    }
}
