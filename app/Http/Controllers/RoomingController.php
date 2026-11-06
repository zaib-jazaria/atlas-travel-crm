<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class RoomingController extends Controller
{
    public function index(Request $request, string $departureId): InertiaResponse
    {
        $departure = $this->departure($request, $departureId);
        $rooms = DB::table('TravelRoom')->where('departureId', $departureId)->orderBy('label')->get();
        $occupancy = DB::table('TravelPassenger')->join('TravelBooking', 'TravelBooking.id', '=', 'TravelPassenger.bookingId')
            ->where('TravelBooking.accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('TravelBooking.departureId', $departureId)
            ->whereNotNull('TravelPassenger.roomId')
            ->select('TravelPassenger.roomId', 'TravelPassenger.id', 'TravelPassenger.fullName', 'TravelBooking.reference')
            ->get()->groupBy('roomId');

        return Inertia::render('Travel/Rooming', [
            'departure' => $departure, 'rooms' => $rooms,
            'occupancy' => $occupancy, 'canManage' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
        ]);
    }

    public function store(Request $request, string $departureId): RedirectResponse
    {
        $this->save($request, $departureId);

        return back()->with('success', 'Room created.');
    }

    public function update(Request $request, string $departureId, string $roomId): RedirectResponse
    {
        $this->save($request, $departureId, $roomId);

        return back()->with('success', 'Room updated.');
    }

    public function destroy(Request $request, string $departureId, string $roomId): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->departure($request, $departureId);
        $room = DB::table('TravelRoom')->where('departureId', $departureId)->where('id', $roomId)->first();
        abort_unless($room, 404);
        if (DB::table('TravelPassenger')->where('roomId', $roomId)->exists()) {
            throw ValidationException::withMessages(['room' => 'Move passengers out of this room first.']);
        }
        DB::table('TravelRoom')->where('departureId', $departureId)->where('id', $roomId)->delete();

        return back()->with('success', 'Room removed.');
    }

    private function save(Request $request, string $departureId, ?string $roomId = null): void
    {
        $this->authorizeManage($request);
        $this->departure($request, $departureId);
        $data = $request->validate([
            'label' => ['required', 'string', 'min:1', 'max:80'],
            'capacity' => ['required', 'integer', 'between:1,8'],
            'type' => ['required', Rule::in(['SINGLE', 'TWIN', 'TRIPLE', 'QUAD', 'OTHER'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        DB::transaction(function () use ($departureId, $roomId, $data): void {
            $room = $roomId ? DB::table('TravelRoom')->where('departureId', $departureId)->where('id', $roomId)->lockForUpdate()->first() : null;
            abort_if($roomId && ! $room, 404);
            $duplicate = DB::table('TravelRoom')->where('departureId', $departureId)->where('label', $data['label'])
                ->when($roomId, fn ($query) => $query->where('id', '!=', $roomId))->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['label' => 'A room with this label already exists on this departure.']);
            }
            if ($room && $data['capacity'] < DB::table('TravelPassenger')->where('roomId', $roomId)->count()) {
                throw ValidationException::withMessages(['capacity' => 'Capacity cannot be lower than the current occupancy.']);
            }
            $values = ['label' => trim($data['label']), 'capacity' => $data['capacity'], 'type' => $data['type'],
                'notes' => $data['notes'] ?? null, 'updatedAt' => now()];
            if ($room) {
                DB::table('TravelRoom')->where('departureId', $departureId)->where('id', $roomId)->update($values);
            } else {
                DB::table('TravelRoom')->insert(['id' => (string) Str::uuid(), 'departureId' => $departureId,
                    ...$values, 'createdAt' => now()]);
            }
        });
    }

    private function departure(Request $request, string $departureId): object
    {
        return RecordAccess::table($request, 'TravelDeparture')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('id', $departureId)->firstOrFail(['id', 'departureDate', 'returnDate', 'packageId']);
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
