<?php

namespace App\Support;

use App\Services\Auth\AgencyAccess;
use Illuminate\Http\Request;

final class AdministrationAccess
{
    public static function allows(Request $request, ?string $permission = null): bool
    {
        $user = $request->user();
        $companyId = $request->attributes->get('atlas.company')?->id;

        if ($user === null || ! is_string($companyId)) {
            return false;
        }
        $access = app(AgencyAccess::class);
        $role = $access->role($user, $companyId);
        if ($role === null) {
            return false;
        }
        $permissions = $access->permissions($role);

        return $permission === null
            ? collect($permissions)->contains(fn (string $key): bool => str_starts_with($key, 'users.'))
            : in_array($permission, $permissions, true) || (str_ends_with($permission, '.view')
                && in_array(substr($permission, 0, -5).'.manage', $permissions, true));
    }

    public static function authorize(Request $request, string $permission): string
    {
        abort_unless(self::allows($request, $permission), 403);

        return $request->attributes->get('atlas.company')->id;
    }
}
