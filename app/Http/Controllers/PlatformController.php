<?php

namespace App\Http\Controllers;

use App\Services\PlatformAgencyService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class PlatformController extends Controller
{
    private const AGENCY_COLUMNS = ['id', 'name', 'code', 'active', 'createdAt'];

    public function __invoke(Request $request): Response
    {
        $agencies = DB::table('AccountBook')->orderByDesc('createdAt')->orderBy('id');
        $counts = DB::table('AccountBook')->selectRaw('COUNT(*) AS total, COUNT(CASE WHEN active THEN 1 END) AS active')->first();
        $total = (int) $counts->total;
        $active = (int) $counts->active;

        return Inertia::render('Platform/Index', [
            'operator' => $request->user()->only(['name', 'email']),
            'counts' => ['total' => $total, 'active' => $active, 'suspended' => $total - $active],
            'recent' => (clone $agencies)->limit(5)->get(self::AGENCY_COLUMNS),
            'agencies' => $agencies->paginate(20, self::AGENCY_COLUMNS),
        ]);
    }

    public function show(Request $request, string $agency): Response
    {
        $record = DB::table('AccountBook')->where('id', $agency)
            ->firstOrFail([...self::AGENCY_COLUMNS, 'tin', 'brn', 'industryCode', 'baseCurrency']);
        $users = DB::table('User')->where('User.accountBookId', $agency)->where('User.is_platform_owner', false);
        $administrators = (clone $users)->join('AtlasCompanyMembership as membership', function ($join): void {
            $join->on('membership.userId', '=', 'User.id')->on('membership.accountBookId', '=', 'User.accountBookId');
        })->join('roles', function ($join): void {
            $join->on('roles.id', '=', 'membership.role_id')->on('roles.accountBookId', '=', 'membership.accountBookId');
        })->leftJoin('AtlasUserInvitation as invitation', 'invitation.userId', '=', 'User.id')
            ->where('roles.name', 'ADMIN')->orderBy('User.createdAt')->orderBy('User.id')
            ->get(['User.id', 'User.name', 'User.email', 'User.active', 'membership.active as membershipActive',
                'invitation.acceptedAt', 'invitation.expiresAt'])
            ->map(function (object $admin): array {
                $status = match (true) {
                    $admin->acceptedAt !== null => 'Accepted',
                    $admin->expiresAt === null => null,
                    Carbon::parse($admin->expiresAt)->isFuture() => 'Pending',
                    default => 'Expired',
                };

                return [
                    'id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email,
                    'active' => (bool) $admin->active, 'membershipActive' => (bool) $admin->membershipActive,
                    'invitationStatus' => $status,
                ];
            });

        return Inertia::render('Platform/Agency', [
            'operator' => $request->user()->only(['name', 'email']),
            'agency' => $record,
            'userCount' => $users->count(),
            'administrators' => $administrators,
        ]);
    }

    public function store(Request $request, PlatformAgencyService $agencies): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'code' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/'],
            'admin_name' => ['required', 'string', 'max:160'],
            'admin_email' => ['required', 'email', 'max:255'],
        ]);
        $code = strtoupper($data['code']);
        $existingCode = DB::table('AccountBook')->whereRaw('LOWER(TRIM(code)) = ?', [strtolower($code)]);
        if ($existingCode->exists()) {
            throw ValidationException::withMessages(['code' => 'This agency code is already in use.']);
        }

        try {
            $result = $agencies->create($request->user(), ['name' => $data['name'], 'code' => $code],
                $data['admin_name'], mb_strtolower($data['admin_email']));
        } catch (UniqueConstraintViolationException $exception) {
            if ($existingCode->exists()) {
                throw ValidationException::withMessages(['code' => 'This agency code is already in use.']);
            }
            throw $exception;
        }

        $redirect = redirect()->route('platform.agencies.show', $result['id']);
        try {
            Mail::to($data['admin_email'])->send($result['invitation']);
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return $redirect->with('status', 'Agency created. The administrator invitation could not be delivered.');
        }

        return $redirect->with('success', 'Agency created and administrator invitation sent.');
    }

    public function update(Request $request, string $agency, PlatformAgencyService $agencies): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'tin' => ['nullable', 'string', 'max:80'],
            'brn' => ['nullable', 'string', 'max:80'],
            'industryCode' => ['nullable', 'string', 'max:40'],
        ]);
        $agencies->updateProfile($request->user(), $agency, $data);

        return redirect()->route('platform.agencies.show', $agency)->with('success', 'Agency profile saved.');
    }

    public function resendInvitation(Request $request, string $agency, string $administrator, PlatformAgencyService $agencies): RedirectResponse
    {
        $result = $agencies->resendInvitation($request->user(), $agency, $administrator);
        $redirect = redirect()->route('platform.agencies.show', $agency);

        try {
            Mail::to($result['email'])->send($result['invitation']);
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return $redirect->with('status', 'The new invitation could not be delivered. The old link is invalid. Resend the invitation to try again.');
        }

        return $redirect->with('success', 'Administrator invitation resent.');
    }

    public function status(Request $request, string $agency, PlatformAgencyService $agencies): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $agencies->setActive($request->user(), $agency, (bool) $data['active']);

        return redirect()->route('platform.agencies.show', $agency)->with('success', $data['active'] ? 'Agency reactivated.' : 'Agency suspended.');
    }
}
