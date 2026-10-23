<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;

final class AssistantContextBuilder
{
    /** @return array<string, mixed> */
    public function build(AssistantActor $actor, string $message): array
    {
        $term = trim(preg_replace('/[^\pL\pN@._ -]/u', ' ', $message) ?? '');
        $like = '%'.mb_substr($term, 0, 80).'%';
        $context = ['company_id' => $actor->companyId, 'timezone' => 'Asia/Kuala_Lumpur', 'role' => $actor->role,
            'actions' => app(AssistantActionRegistry::class)->names()];

        if (in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true) && $actor->allowsPermission('travel.bookings.view')) {
            $context['booking_candidates'] = DB::table('TravelBooking as booking')
                ->leftJoin('TravelCustomer as customer', 'customer.id', '=', 'booking.customerId')
                ->leftJoin('TravelPackage as package', 'package.id', '=', 'booking.packageId')
                ->where('booking.accountBookId', $actor->companyId)
                ->when($actor->role === 'CLERK', fn ($query) => $query->where('booking.salesUserId', $actor->user->id))
                ->where(fn ($query) => $query->where('booking.reference', 'like', $like)->orWhere('customer.name', 'like', $like)
                    ->orWhere('package.name', 'like', $like))
                ->orderByDesc('booking.createdAt')->limit(8)
                ->get(['booking.reference', 'booking.status', 'customer.name as customer', 'package.name as package', 'booking.requestedDepartureDate'])
                ->map(fn (object $row): array => (array) $row)->all();
        }

        if (in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true) && $actor->allowsPermission('travel.packages.view')) {
            $context['package_candidates'] = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('active', true)
                ->where(fn ($query) => $query->where('name', 'like', $like)->orWhere('destination', 'like', $like))
                ->orderBy('name')->limit(8)->get(['name', 'destination', 'durationDays', 'listPrice'])->map(fn (object $row): array => (array) $row)->all();
        }

        if (in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true) && $actor->allowsPermission('hr.employees.view')) {
            $context['employee_candidates'] = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('employmentStatus', 'ACTIVE')
                ->where(fn ($query) => $query->where('fullName', 'like', $like)->orWhere('employeeNo', 'like', $like))
                ->when($actor->role === 'CLERK', fn ($query) => $query->where(fn ($scope) => $scope->where('userId', $actor->user->id)->orWhere('managerUserId', $actor->user->id)))
                ->limit(8)->get(['fullName', 'employeeNo'])->map(fn (object $row): array => (array) $row)->all();
        }

        return $context;
    }
}
