<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\AgencyAccess;
use App\Services\Auth\AgencyIdentity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class AuthenticatedSessionController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        return Inertia::render('Auth/Login', ['platform' => $request->routeIs('platform.*')]);
    }

    public function store(Request $request, AgencyIdentity $identities): RedirectResponse
    {
        $platform = $request->routeIs('platform.*');
        $data = $request->validate([
            'agency_code' => [$platform ? 'prohibited' : 'required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string'],
        ]);
        $company = $platform ? null : $identities->agency($data['agency_code']);
        $user = $identities->find($data['email'], $company?->id, $platform);
        $guard = Auth::guard($platform ? 'platform' : 'web');
        $valid = $guard->attempt(['id' => $user?->id, 'email' => $user?->email, 'accountBookId' => $platform ? null : $company?->id,
            'is_platform_owner' => $platform, 'active' => true, 'password' => $data['password']]);
        if ($valid && ! $platform && app(AgencyAccess::class)->role($guard->user(), $company->id) === null) {
            $guard->logout();
            $valid = false;
        }
        if (! $valid) {
            return back()->withErrors(['email' => 'These login details could not be verified.'])->onlyInput('email', 'agency_code');
        }
        $request->session()->regenerate();
        if (! $platform) {
            $request->session()->put('atlas_account_book_id', $company->id);
        }

        return redirect()->route($platform ? 'platform.index' : 'dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        Auth::guard('platform')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route($request->routeIs('platform.*') ? 'platform.login' : 'login');
    }
}
