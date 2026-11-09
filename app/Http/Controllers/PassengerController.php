<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class PassengerController extends Controller
{
    public function bookings(Request $request): InertiaResponse
    {
        Gate::authorize('manage-visa-pipeline');
        $companyId = $request->attributes->get('atlas.company')->id;
        $role = $request->attributes->get('atlas.role');
        $grammar = DB::connection()->getQueryGrammar();
        $bookings = DB::table('TravelBooking as booking')
            ->join('TravelCustomer as customer', function ($join) use ($companyId): void {
                $join->on('customer.id', '=', 'booking.customerId')->where('customer.accountBookId', '=', $companyId);
            })
            ->join('TravelPackage as package', function ($join) use ($companyId): void {
                $join->on('package.id', '=', 'booking.packageId')->where('package.accountBookId', '=', $companyId);
            })
            ->leftJoin('TravelDeparture as departure', function ($join) use ($companyId): void {
                $join->on('departure.id', '=', 'booking.departureId')->where('departure.accountBookId', '=', $companyId);
            })
            ->where('booking.accountBookId', $companyId)
            ->where('booking.status', 'CONFIRMED')
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('booking.salesUserId', $request->user()->id))
            ->select([
                'booking.id', 'booking.reference', 'booking.travelers', 'customer.name as customerName',
                'package.name as packageName', 'package.destination',
            ])
            ->selectRaw('COALESCE('.$grammar->wrap('departure.departureDate').', '.$grammar->wrap('booking.requestedDepartureDate').') as '.$grammar->wrap('departureDate'))
            ->selectSub(DB::table('TravelPassenger')->selectRaw('COUNT(*)')
                ->whereColumn('TravelPassenger.bookingId', 'booking.id'), 'passengerCount')
            ->orderByDesc('departureDate')->orderBy('booking.reference')
            ->paginate(25)->withQueryString();

        return Inertia::render('Travel/PassengerBookings', [
            'bookings' => $bookings,
        ]);
    }

    public function index(Request $request, string $bookingId): InertiaResponse
    {
        Gate::authorize('manage-visa-pipeline');
        $booking = $this->booking($request, $bookingId);
        $rooms = $booking->departureId ? DB::table('TravelRoom')->where('departureId', $booking->departureId)->orderBy('label')->get(['id', 'label', 'type', 'capacity']) : collect();

        return Inertia::render('Travel/Passengers', [
            'booking' => $booking,
            'passengers' => DB::table('TravelPassenger')->where('bookingId', $bookingId)->orderBy('createdAt')->get(),
            'rooms' => $rooms,
            'canManage' => $request->attributes->get('atlas.role') !== 'VIEWER' && $booking->status === 'CONFIRMED',
        ]);
    }

    public function data(Request $request, string $bookingId): JsonResponse
    {
        Gate::authorize('manage-visa-pipeline');
        $booking = $this->booking($request, $bookingId);

        return response()->json([
            'passengers' => DB::table('TravelPassenger')->where('bookingId', $bookingId)->orderBy('createdAt')->get(),
            'rooms' => $booking->departureId
                ? DB::table('TravelRoom')->where('departureId', $booking->departureId)->orderBy('label')->get(['id', 'label', 'type', 'capacity'])
                : [],
            'canManage' => $request->attributes->get('atlas.role') !== 'VIEWER' && $booking->status === 'CONFIRMED',
        ]);
    }

    public function store(Request $request, string $bookingId): RedirectResponse
    {
        $this->save($request, $bookingId);

        return back()->with('success', 'Passenger added.');
    }

    public function update(Request $request, string $bookingId, string $passengerId): RedirectResponse
    {
        $this->save($request, $bookingId, $passengerId);

        return back()->with('success', 'Passenger updated.');
    }

    public function destroy(Request $request, string $bookingId, string $passengerId): RedirectResponse
    {
        $this->authorizeWrite($request);
        $this->booking($request, $bookingId);
        $deleted = DB::table('TravelPassenger')->where('bookingId', $bookingId)->where('id', $passengerId)->delete();
        abort_unless($deleted, 404);

        return back()->with('success', 'Passenger removed.');
    }

    private function save(Request $request, string $bookingId, ?string $passengerId = null): void
    {
        $this->authorizeWrite($request);
        $data = $request->validate([
            'fullName' => ['required', 'string', 'min:2', 'max:160'],
            'category' => ['required', Rule::in(['ADULT', 'CHILD', 'INFANT'])],
            'gender' => ['nullable', 'string', 'max:20'], 'dateOfBirth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'nationality' => ['nullable', 'string', 'size:2'],
            'visaStatus' => ['required', Rule::in(['NOT_REQUIRED', 'PENDING_DOCS', 'SUBMITTED', 'APPROVED', 'REJECTED'])],
            'passportChecked' => ['required', 'boolean'], 'visaDocsChecked' => ['required', 'boolean'],
            'ticketChecked' => ['required', 'boolean'], 'notes' => ['nullable', 'string', 'max:2000'], 'roomId' => ['nullable', 'uuid'],
        ]);
        DB::transaction(function () use ($request, $bookingId, $passengerId, $data): void {
            $booking = $this->booking($request, $bookingId, true);
            if ($booking->status !== 'CONFIRMED') {
                throw ValidationException::withMessages(['passenger' => 'Passenger records require a confirmed booking.']);
            }
            $existing = $passengerId ? DB::table('TravelPassenger')->where('bookingId', $bookingId)->where('id', $passengerId)->first() : null;
            abort_if($passengerId && ! $existing, 404);
            if (! $passengerId && DB::table('TravelPassenger')->where('bookingId', $bookingId)->count() >= $booking->travelers) {
                throw ValidationException::withMessages(['passenger' => 'All booked seats already have passenger records.']);
            }
            if ($data['roomId'] ?? null) {
                $room = DB::table('TravelRoom')->where('departureId', $booking->departureId)->where('id', $data['roomId'])->lockForUpdate()->first();
                if (! $room) {
                    throw ValidationException::withMessages(['roomId' => 'Choose a room on this departure.']);
                }
                $occupied = DB::table('TravelPassenger')->where('roomId', $room->id)->when($passengerId, fn ($query) => $query->where('id', '!=', $passengerId))->count();
                if ($occupied >= $room->capacity) {
                    throw ValidationException::withMessages(['roomId' => 'The selected room is full.']);
                }
            }
            $values = [
                'fullName' => trim($data['fullName']), 'category' => $data['category'], 'gender' => $data['gender'] ?? null,
                'dateOfBirth' => $data['dateOfBirth'] ?? null, 'nationality' => strtoupper($data['nationality'] ?? '') ?: null,
                'visaStatus' => $data['visaStatus'], 'passportChecked' => $data['passportChecked'],
                'visaDocsChecked' => $data['visaDocsChecked'], 'ticketChecked' => $data['ticketChecked'],
                'notes' => $data['notes'] ?? null, 'roomId' => $data['roomId'] ?? null, 'updatedAt' => now(),
            ];
            if ($existing) {
                DB::table('TravelPassenger')->where('bookingId', $bookingId)->where('id', $passengerId)->update($values);
            } else {
                DB::table('TravelPassenger')->insert(['id' => (string) Str::uuid(), 'bookingId' => $bookingId, ...$values, 'createdAt' => now()]);
            }
        });
    }

    private function booking(Request $request, string $bookingId, bool $lock = false): object
    {
        $query = DB::table('TravelBooking')->where('accountBookId', $request->attributes->get('atlas.company')->id)->where('id', $bookingId);
        if (RecordAccess::restricted($request)) {
            $query->where('salesUserId', $request->user()->id);
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        $booking = $query->firstOrFail(['id', 'reference', 'status', 'travelers', 'departureId']);
        abort_if($booking->departureId && ! DB::table('TravelDeparture')
            ->where('accountBookId', $request->attributes->get('atlas.company')->id)->where('id', $booking->departureId)->exists(), 404);

        return $booking;
    }

    private function authorizeWrite(Request $request): void
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
        Gate::authorize('manage-visa-pipeline');
    }
}
