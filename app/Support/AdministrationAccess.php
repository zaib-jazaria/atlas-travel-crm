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
            && $user->role_id !== null
            && ($user->hasPermission($permission) || (str_ends_with($permission, '.view')
                && $user->hasPermission(substr($permission, 0, -5).'.manage'))
                || ($permission === 'users.view' && $user->assignedRole?->permissions()->whereLike('name', 'users.%')->exists()));
    }

    public static function authorize(Request $request, string $permission): string
    {
        abort_unless(self::allows($request, $permission), 403);

        return $request->attributes->get('atlas.company')->id;
    }
}
