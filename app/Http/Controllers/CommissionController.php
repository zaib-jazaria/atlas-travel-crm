<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class CommissionController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $bookings = DB::table('TravelBooking as booking')->join('TravelCustomer as customer', function ($join): void {
            $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
        })
            ->join('TravelPackage as package', function ($join): void {
                $join->on('package.id', '=', 'booking.packageId')->on('package.accountBookId', '=', 'booking.accountBookId');
            })
            ->join('User as salesperson', 'salesperson.id', '=', 'booking.salesUserId')
            ->where('booking.accountBookId', $companyId)->where('customer.accountBookId', $companyId)
            ->where('package.accountBookId', $companyId)->where('booking.status', '!=', 'CANCELLED')
            ->when($request->query('attention') === 'pending', fn ($query) => $query->where('booking.commissionStatus', 'PENDING'))
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('booking.salesUserId', $request->user()->id))
            ->orderByDesc('booking.createdAt')
            ->paginate(25, ['booking.id', 'booking.reference', 'booking.travelers', 'booking.listUnitPrice', 'booking.discountPerTraveler',
                'booking.total', 'booking.commissionType', 'booking.commissionValue', 'booking.commissionUnit',
                'booking.commissionAmount', 'booking.commissionStatus', 'customer.name as customerName',
                'package.name as packageName', 'salesperson.name as salespersonName']);

        return Inertia::render('Travel/Commissions', ['bookings' => $bookings,
            'attention' => $request->query('attention') === 'pending' ? 'pending' : null,
            'canManage' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeManage($request);
        Gate::authorize('override-commission');
        $data = $request->validate(['commissionType' => ['required', Rule::in(['PERCENT', 'FIXED'])],
            'commissionUnit' => ['required', Rule::in(['PER_TRAVELER', 'PER_BOOKING'])],
            'commissionValue' => ['required', 'numeric', 'min:0', 'max:999999', 'decimal:0,4']]);
        DB::transaction(function () use ($request, $id, $data): void {
            $booking = $this->booking($request, $id);
            if ($booking->commissionStatus !== 'PENDING') {
                throw ValidationException::withMessages(['commission' => 'Only pending commissions can be edited.']);
            }
            if ($data['commissionType'] === 'PERCENT' && $data['commissionValue'] > 100) {
                throw ValidationException::withMessages(['commissionValue' => 'Percentage commission cannot exceed 100%.']);
            }
            $listTotal = (float) $booking->listUnitPrice * $booking->travelers;
            $saleTotal = $this->passengerSales($booking);
            $factor = $listTotal > 0 ? $saleTotal / $listTotal : 0;
            $fixedBase = $data['commissionUnit'] === 'PER_TRAVELER' ? $data['commissionValue'] * $booking->travelers : $data['commissionValue'];
            $amount = $data['commissionType'] === 'PERCENT' ? $saleTotal * $data['commissionValue'] / 100 : $fixedBase * $factor;
            DB::table('TravelBooking')->where('id', $id)->update(['commissionType' => $data['commissionType'],
                'commissionUnit' => $data['commissionUnit'], 'commissionValue' => $data['commissionValue'],
                'commissionAmount' => round($amount, 2), 'updatedAt' => now()]);
        });

        return back()->with('success', 'Commission updated.');
    }

    public function decision(Request $request, string $id): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate(['status' => ['required', Rule::in(['APPROVED', 'PAID', 'VOID'])]]);
        DB::transaction(function () use ($request, $id, $data): void {
            $booking = $this->booking($request, $id);
            $allowed = match ($data['status']) {
                'APPROVED', 'VOID' => $booking->commissionStatus === 'PENDING',
                'PAID' => $booking->commissionStatus === 'APPROVED',
            };
            if (! $allowed) {
                throw ValidationException::withMessages(['status' => 'This commission state transition is not allowed.']);
            }
            DB::table('TravelBooking')->where('id', $id)->update(['commissionStatus' => $data['status'], 'updatedAt' => now()]);
        });

        return back()->with('success', 'Commission status updated.');
    }

    private function booking(Request $request, string $id): object
    {
        return RecordAccess::table($request, 'TravelBooking')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('id', $id)->where('status', '!=', 'CANCELLED')->lockForUpdate()->firstOrFail();
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }

    private function passengerSales(object $booking): float
    {
        $legacyPrice = (float) $booking->listUnitPrice - (float) $booking->discountPerTraveler;
        $categories = [
            [(int) ($booking->adults ?? $booking->travelers), $booking->adultUnitPrice ?? null],
            [(int) ($booking->childrenWithBed ?? $booking->children ?? 0), $booking->childWithBedUnitPrice ?? null],
            [(int) ($booking->childrenWithoutBed ?? 0), $booking->childWithoutBedUnitPrice ?? null],
            [(int) ($booking->infants ?? 0), $booking->infantUnitPrice ?? null],
            [(int) ($booking->single ?? 0), $booking->singleUnitPrice ?? null],
        ];

        return array_sum(array_map(fn (array $category): float => $category[0] * (float) ($category[1] ?? $legacyPrice), $categories));
    }
}
