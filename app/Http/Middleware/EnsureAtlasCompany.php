<?php

namespace App\Http\Middleware;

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
        if (! DB::table('User')->where('id', $user->id)->where('active', true)->exists()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        $memberships = DB::table('AtlasCompanyMembership')
            ->where('userId', $user->id)
            ->where('active', true)
            ->get(['accountBookId', 'role']);

        $allowedIds = $memberships->pluck('accountBookId')->push($user->accountBookId)->filter()->unique()->values();
        $companies = DB::table('AccountBook')
            ->where('active', true)
            ->whereIn('id', $allowedIds)
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'baseCurrency']);

        abort_if($companies->isEmpty(), 403, 'Your Atlas login is not assigned to an active company.');

        $selectedId = $request->session()->get('atlas_account_book_id', $user->accountBookId);
        $company = $companies->firstWhere('id', $selectedId) ?? $companies->first();

        $request->session()->put('atlas_account_book_id', $company->id);
        $request->attributes->set('atlas.company', $company);
        $request->attributes->set('atlas.companies', $companies);
        $membershipRole = $memberships->firstWhere('accountBookId', $company->id)?->role;
        $request->attributes->set('atlas.role', $membershipRole ?? ($user->accountBookId === $company->id ? $user->role : 'VIEWER'));

        return $next($request);
    }
}
