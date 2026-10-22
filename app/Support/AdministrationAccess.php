<?php

namespace App\Support;

use Illuminate\Http\Request;

final class AdministrationAccess
{
    public static function allows(Request $request, string $permission = 'users.view'): bool
    {
        $user = $request->user();
        $companyId = $request->attributes->get('atlas.company')?->id;

        return $user !== null && $user->active && $companyId !== null && $user->accountBookId === $companyId
            && in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true)
            && $user->role_id !== null && in_array($user->assignedRole?->name, ['OWNER', 'ADMIN'], true)
            && $user->hasPermission($permission);
    }

    public static function authorize(Request $request, string $permission): string
    {
        abort_unless(self::allows($request, $permission), 403);

        return $request->attributes->get('atlas.company')->id;
    }
}
