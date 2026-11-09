<?php

namespace App\Http\Middleware;

use App\Support\AdministrationAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => fn () => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'role' => fn () => $request->attributes->get('atlas.role'),
                    'staffId' => $request->user()->staffId,
                    'photoUrl' => $request->user()->photoData
                        ? route('profile.photo', ['v' => $request->user()->updatedAt?->getTimestamp() ?? 0])
                        : null,
                ] : null,
            ],
            'atlas' => [
                'company' => fn () => $request->attributes->get('atlas.company'),
                'companies' => fn () => $request->attributes->get('atlas.companies', []),
                'role' => fn () => $request->attributes->get('atlas.role'),
                'roleLabel' => fn () => $request->attributes->get('atlas.role_label'),
                'branding' => fn (): array => ['logoUrl' => route('company.logo')],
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
                'openBookingId' => fn (): ?string => $request->session()->get('openBookingId'),
                'openInvoiceBookingId' => fn (): ?string => $request->session()->get('openInvoiceBookingId'),
            ],
        ];
    }

    private function attendanceWidget(Request $request): array
    {
        $user = $request->user();
        $companyId = $request->attributes->get('atlas.company')?->id;
        if (! $user || ! $companyId || ! Schema::hasTable('AtlasEmployee')) {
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
}
