<?php

namespace Tests;

use App\Support\AccessPermissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Upgrades older reduced SQLite fixtures to the agency authorization schema. */
final class LegacyAgencyFixture
{
    public static function schema(): void
    {
        TwoAgencyFixture::assertDisposableDatabase();
        if (! Schema::hasColumn('User', 'is_platform_owner')) {
            Schema::table('User', fn (Blueprint $table) => $table->boolean('is_platform_owner')->default(false));
        }
        foreach (['roles', 'permissions'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropUnique(['name']);
                $blueprint->string('accountBookId')->nullable();
                $blueprint->unique(['accountBookId', 'name']);
                $blueprint->unique(['accountBookId', 'id']);
                $blueprint->foreign('accountBookId')->references('id')->on('AccountBook');
            });
        }
        Schema::table('permission_role', function (Blueprint $table): void {
            $table->string('accountBookId')->nullable();
            $table->foreign(['accountBookId', 'role_id'])->references(['accountBookId', 'id'])->on('roles')->cascadeOnDelete();
            $table->foreign(['accountBookId', 'permission_id'])->references(['accountBookId', 'id'])->on('permissions')->cascadeOnDelete();
        });
        Schema::table('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->foreignId('role_id')->nullable();
            $table->foreign(['accountBookId', 'role_id'])->references(['accountBookId', 'id'])->on('roles')->restrictOnDelete();
        });
    }

    /** Explicit fixture setup, never production identity inference. */
    public static function memberships(): void
    {
        TwoAgencyFixture::assertDisposableDatabase();
        foreach (DB::table('User')->get() as $user) {
            $membership = DB::table('AtlasCompanyMembership')->where('userId', $user->id)->where('accountBookId', $user->accountBookId)->first();
            if ($membership?->role_id !== null) {
                continue;
            }
            $roleId = $user->role_id ?? DB::table('roles')->where('accountBookId', $user->accountBookId)
                ->where('name', AccessPermissions::roleName($user->role))->value('id');
            if (! $roleId) {
                continue;
            }
            if ($membership) {
                DB::table('AtlasCompanyMembership')->where('id', $membership->id)->update(['role_id' => $roleId]);
            } else {
                DB::table('AtlasCompanyMembership')->insert(['id' => (string) Str::uuid(), 'userId' => $user->id,
                    'accountBookId' => $user->accountBookId, 'role' => $user->role, 'role_id' => $roleId, 'active' => $user->active]);
            }
        }
    }
}
