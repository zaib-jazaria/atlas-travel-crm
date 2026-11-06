<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BookingEditRequestController extends Controller
{
    public function store(Request $request, string $id): RedirectResponse
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        DB::transaction(function () use ($request, $companyId, $id, $data): void {
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)
                ->when(RecordAccess::restricted($request), fn ($query) => $query->where('salesUserId', $request->user()->id))
                ->lockForUpdate()->first();
            abort_unless($booking, 404);
            if ($booking->status !== 'QUOTED' || $booking->financeInvoiceId || DB::table('TravelBookingPayment')->where('bookingId', $id)->exists()) {
                throw ValidationException::withMessages(['reason' => 'Only an accepted quotation without an invoice or receipt can be revised.']);
            }
            $accepted = DB::table('TravelQuoteRevision')->where('bookingId', $id)->orderByDesc('version')->value('status');
            if ($accepted !== 'ACCEPTED') {
                throw ValidationException::withMessages(['reason' => 'This quotation is not currently accepted.']);
            }
            if (DB::table('AtlasBookingEditRequest')->where('bookingId', $id)->whereIn('status', ['PENDING', 'APPROVED'])->exists()) {
                throw ValidationException::withMessages(['reason' => 'An edit request is already pending or approved.']);
            }
            DB::table('AtlasBookingEditRequest')->insert([
                'id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'bookingId' => $id,
                'requestedById' => $request->user()->id, 'reason' => trim($data['reason']), 'status' => 'PENDING',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return back()->with('success', 'Edit request sent for superior approval.');
    }

    public function decide(Request $request, string $id): RedirectResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
        $data = $request->validate(['decision' => ['required', Rule::in(['APPROVED', 'REJECTED'])], 'note' => ['nullable', 'string', 'max:2000']]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($request, $companyId, $id, $data): void {
            $edit = DB::table('AtlasBookingEditRequest')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($edit, 404);
            if ($edit->status !== 'PENDING') {
                throw ValidationException::withMessages(['decision' => 'This request has already been reviewed.']);
            }
            if ($edit->requestedById === $request->user()->id) {
                throw ValidationException::withMessages(['decision' => 'The requester cannot approve their own edit.']);
            }
            DB::table('AtlasBookingEditRequest')->where('id', $id)->update([
                'status' => $data['decision'], 'decisionNote' => $data['note'] ?? null,
                'decidedById' => $request->user()->id, 'decidedAt' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return back()->with('success', 'Booking edit request '.$data['decision'].'.');
    }
}
