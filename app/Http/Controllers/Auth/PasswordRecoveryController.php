<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AgencyIdentity;
use App\Services\Auth\UserIdentityProtection;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class PasswordRecoveryController extends Controller
{
    public function requestForm(Request $request): InertiaResponse
    {
        return Inertia::render('Auth/ForgotPassword', ['platform' => $request->routeIs('platform.*')]);
    }

    public function sendLink(Request $request, AgencyIdentity $identities): RedirectResponse
    {
        $platform = $request->routeIs('platform.*');
        $data = $request->validate(['agency_code' => [$platform ? 'prohibited' : 'required', 'string', 'max:100'], 'email' => ['required', 'email', 'max:255']]);
        $company = $platform ? null : $identities->agency($data['agency_code']);
        $user = $identities->find($data['email'], $company?->id, $platform);
        if ($user) {
            Password::broker($platform ? 'platform_users' : 'users')->sendResetLink($this->credentials($user));
        }

        return back()->with('status', 'If a matching account exists, reset instructions have been sent.');
    }

    public function resetForm(Request $request, string $token): InertiaResponse
    {
        return Inertia::render('Auth/ResetPassword', ['token' => $token, 'email' => $request->string('email')->toString(),
            'agencyCode' => $request->string('agency_code')->toString(), 'platform' => $request->routeIs('platform.*')]);
    }

    public function reset(Request $request, AgencyIdentity $identities): RedirectResponse
    {
        $platform = $request->routeIs('platform.*');
        $data = $request->validate([
            'agency_code' => [$platform ? 'prohibited' : 'required', 'string', 'max:100'],
            'token' => ['required', 'string'], 'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->letters()->numbers()],
        ]);
        $company = $platform ? null : $identities->agency($data['agency_code']);
        $candidate = $identities->find($data['email'], $company?->id, $platform);
        $status = Password::INVALID_USER;
        if ($candidate) {
            $status = DB::transaction(function () use ($candidate, $data, $platform, $identities): string {
                $locks = app(UserIdentityProtection::class);
                if ($candidate->accountBookId !== null) {
                    $locks->lockCompany($candidate->accountBookId);
                }
                $user = $locks->lockUser($candidate->id);
                $current = $identities->find($data['email'], $candidate->accountBookId, $platform);
                if (! $current || $current->id !== $user->id || $user->accountBookId !== $candidate->accountBookId) {
                    return Password::INVALID_USER;
                }

                return Password::broker($platform ? 'platform_users' : 'users')->reset([
                    ...$this->credentials($user), 'token' => $data['token'], 'password' => $data['password'],
                ], function (User $user, string $password): void {
                    $user->forceFill(['passwordHash' => Hash::make($password)])->save();
                    event(new PasswordReset($user));
                });
            });
        }
        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route($platform ? 'platform.login' : 'login')->with('success', 'Your password has been reset. Sign in with your new password.');
        }

        return back()->withErrors(['email' => 'This reset link is invalid or has expired. Request a new one and try again.'])->onlyInput('email', 'agency_code');
    }

    /** @return array{id: string, email: string, accountBookId: ?string, is_platform_owner: bool, active: bool} */
    private function credentials(User $user): array
    {
        return ['id' => $user->id, 'email' => $user->email, 'accountBookId' => $user->accountBookId,
            'is_platform_owner' => $user->accountBookId === null, 'active' => true];
    }
}
