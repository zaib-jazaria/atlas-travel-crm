<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\AgencyAccess;
use App\Support\AccessPermissions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureAtlasCompany
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user !== null, 403);
        $identity = User::query()->whereKey($user->id)->where('active', true)->first(['id', 'accountBookId', 'is_platform_owner']);
        if (! $identity) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }
        abort_if($identity->accountBookId === null || $identity->is_platform_owner, 403, 'Sign in with an agency account.');

        $memberships = DB::table('AtlasCompanyMembership')
            ->where('userId', $user->id)
            ->where('accountBookId', $identity->accountBookId)
            ->where('active', true)
            ->get(['accountBookId', 'role']);

        $allowedIds = $memberships->pluck('accountBookId')->filter()->unique()->values();
        $companies = DB::table('AccountBook')
            ->where('active', true)
            ->whereIn('id', $allowedIds)
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'baseCurrency']);

        abort_if($companies->isEmpty(), 403, 'Your Atlas login is not assigned to an active company.');

        $selectedId = $request->session()->get('atlas_account_book_id');
        if ($request->routeIs('company.switch') && is_string($request->input('company_id'))) {
            // A switch target is only a selector; companies above are membership-validated.
            $selectedId = $request->input('company_id');
        }
        $company = $companies->firstWhere('id', $selectedId);
        if ($company === null && ($selectedId !== null || $request->session()->has('atlas_account_book_id'))) {
            abort(403, 'The selected agency is not available to this membership.');
        }
        $company ??= $companies->first();

        $role = app(AgencyAccess::class)->role($user, $company->id);
        abort_unless($role !== null, 403, 'An active agency membership with an agency role is required.');

        $request->session()->put('atlas_account_book_id', $company->id);
        $request->attributes->set('atlas.company', $company);
        $request->attributes->set('atlas.companies', $companies);
        $request->attributes->set('atlas.role', AccessPermissions::legacyRole($role->name));

        return $next($request);
    }
}
