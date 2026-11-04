<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\UserInvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class UserInvitationController extends Controller
{
    public function __construct(private UserInvitationService $invitations) {}

    public function show(Request $request, string $token): Response
    {
        $user = $this->invitations->recipient($token);

        $response = Inertia::render('Auth/SetupPassword', [
            'token' => $token, 'recipient' => $user?->only(['name', 'email']),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()]]);
        $this->invitations->accept($token, $data['password']);

        return redirect()->route('login')->with('success', 'Your account is ready. Sign in with your email and new password.');
    }
}
