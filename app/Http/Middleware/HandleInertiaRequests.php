<?php

namespace App\Http\Middleware;

use Carbon\CarbonImmutable;
use App\Support\AdministrationAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'role' => $request->user()->role,
                    'staffId' => $request->user()->staffId,
                    'photoData' => $this->photoDataUri($request),
                ] : null,
            ],
            'atlas' => [
                'company' => fn () => $request->attributes->get('atlas.company'),
                'companies' => fn () => $request->attributes->get('atlas.companies', []),
                'role' => fn () => $request->attributes->get('atlas.role'),
                'roleLabel' => fn () => $request->attributes->get('atlas.role_label'),
                'branding' => fn () => $this->companyBranding($request),
                'permissions' => fn () => $request->attributes->get('atlas.permissions'),
                'canManageUsers' => fn (): bool => AdministrationAccess::allows($request),
                'assistantEnabled' => (bool) config('assistant.enabled'),
                'inactivityTimeoutMinutes' => max(0, (int) config('session.idle_logout_minutes')),
            ],
            'attendanceWidget' => fn (): array => $this->attendanceWidget($request),
            'flash' => [
                'success' => fn (): ?string => $request->session()->get('success'),
                'status' => fn (): ?string => $request->session()->get('status'),
                'quoteUrl' => fn (): ?string => $request->session()->get('quoteUrl'),
                'quoteDelivery' => fn (): ?array => $request->session()->get('quoteDelivery'),
            ],
        ];
    }

    private function attendanceWidget(Request $request): array
    {
        $user = $request->user();
        $companyId = $request->attributes->get('atlas.company')?->id;
        if (! $user || ! $companyId) {
            return ['employeeName' => null, 'clockIn' => null, 'canManageEmployees' => false];
        }

        $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)
            ->where('userId', $user->id)->where('employmentStatus', 'ACTIVE')->first(['id', 'fullName']);
        if (! $employee) {
            return ['employeeName' => null, 'clockIn' => null,
                'canManageEmployees' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true)];
        }

        $open = DB::table('AtlasHrAttendance')->where('accountBookId', $companyId)->where('employeeId', $employee->id)
            ->whereNull('clockOut')->orderByDesc('clockIn')->first(['clockIn']);

        return [
            'employeeName' => $employee->fullName,
            'clockIn' => $open ? CarbonImmutable::parse($open->clockIn, 'UTC')->timezone('Asia/Kuala_Lumpur')->toIso8601String() : null,
            'canManageEmployees' => false,
        ];
    }

    private function photoDataUri(Request $request): ?string
    {
        $user = $request->user();
        $mimeType = $user?->photoMimeType;
        $data = $user?->photoData;

        if (
            ! is_string($mimeType)
            || ! in_array($mimeType, ['image/png', 'image/jpeg', 'image/webp'], true)
            || ! is_string($data)
            || strlen($data) > 1_400_000
            || preg_match('/^[A-Za-z0-9+\/]*={0,2}$/D', $data) !== 1
        ) {
            return null;
        }

        return "data:{$mimeType};base64,{$data}";
    }

    private function companyBranding(Request $request): array
    {
        $companyId = $request->attributes->get('atlas.company')?->id;
        if (! $companyId) {
            return ['logoData' => null];
        }

        $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(['logoData', 'logoMimeType']);
        $data = $profile?->logoData;
        $mimeType = $profile?->logoMimeType;
        $valid = is_string($data) && strlen($data) <= 600_000
            && is_string($mimeType) && in_array($mimeType, ['image/png', 'image/jpeg', 'image/webp'], true)
            && preg_match('/^[A-Za-z0-9+\/]*={0,2}$/D', $data) === 1;

        return ['logoData' => $valid ? "data:{$mimeType};base64,{$data}" : null];
    }
}
