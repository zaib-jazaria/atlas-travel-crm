<?php

namespace App\Services\Travel;

use App\Support\TravelInvoiceSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BookingConfirmationService
{
    public function __construct(private TravelInvoiceSync $invoiceSync) {}

    /** @return array{booking_id: string, status: string, invoice_error: ?string} */
    public function confirm(string $companyId, string $userId, string $role, string $id): array
    {
        abort_if($role === 'VIEWER', 403);
        DB::transaction(function () use ($userId, $role, $companyId, $id): void {
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)
                ->when($role === 'CLERK', fn ($query) => $query->where('salesUserId', $userId))->first();
            abort_unless($booking, 404);
            if ($booking->status === 'CONFIRMED') {
                return;
            }
            $scheduledDay = $booking->departureId ? DB::table('TravelDeparture')->where('accountBookId', $companyId)
                ->where('id', $booking->departureId)->value('departureDate') : null;
            $requestedDay = $scheduledDay ?? $booking->requestedDepartureDate ?? $booking->id;
            $requestedDay = $scheduledDay || $booking->requestedDepartureDate ? Carbon::parse($requestedDay)->toDateString() : $requestedDay;
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["{$companyId}:{$booking->packageId}:{$requestedDay}"]);
            }
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            if ($booking->status !== 'QUOTED') {
                throw ValidationException::withMessages(['booking' => 'Only an open quotation can be confirmed.']);
            }
            $latest = DB::table('TravelQuoteRevision')->where('bookingId', $id)->orderByDesc('version')->first(['status']);
            if (! $latest || $latest->status !== 'ACCEPTED') {
                throw ValidationException::withMessages(['booking' => 'The latest customer quotation must be accepted first.']);
            }
            $package = DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $booking->packageId)->first();
            abort_unless($package, 404);
            $departure = $booking->departureId ? DB::table('TravelDeparture')->where('accountBookId', $companyId)
                ->where('id', $booking->departureId)->lockForUpdate()->first() : null;
            abort_if($booking->departureId && (! $departure || $departure->packageId !== $package->id), 422, 'The booking departure must belong to this agency and package.');
            if (! $departure && $booking->requestedDepartureDate) {
                $day = Carbon::parse($booking->requestedDepartureDate)->toDateString();
                $departure = DB::table('TravelDeparture')->where('accountBookId', $companyId)
                    ->where('packageId', $package->id)->whereDate('departureDate', $day)
                    ->whereNotIn('status', ['CANCELLED', 'COMPLETED'])->lockForUpdate()->first();
                if (! $departure) {
                    $departureId = (string) Str::uuid();
                    $now = now();
                    DB::table('TravelDeparture')->insert(['id' => $departureId, 'accountBookId' => $companyId,
                        'packageId' => $package->id, 'departureDate' => $day,
                        'returnDate' => Carbon::parse($day)->addDays(max(0, $package->durationDays - 1))->toDateString(),
                        'minimumPax' => $package->defaultMinPax ?? $booking->travelers, 'maximumPax' => $package->defaultMaxPax,
                        'status' => 'OPEN', 'instructions' => $package->specialRequirements, 'created_by_id' => $userId, 'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now]);
                    $departure = DB::table('TravelDeparture')->where('id', $departureId)->first();
                }
            }
            if (! $departure || in_array($departure->status, ['CANCELLED', 'COMPLETED', 'FULL'], true)) {
                throw ValidationException::withMessages(['booking' => 'Choose an open scheduled departure or a custom date.']);
            }
            $reserved = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('departureId', $departure->id)
                ->where('status', 'CONFIRMED')->sum('travelers');
            if ($departure->maximumPax && $reserved + $booking->travelers > $departure->maximumPax) {
                throw ValidationException::withMessages(['booking' => 'This departure does not have enough remaining seats.']);
            }
            DB::table('TravelBooking')->where('id', $id)->where('status', 'QUOTED')
                ->update(['departureId' => $departure->id, 'requestedDepartureDate' => null, 'status' => 'CONFIRMED', 'updatedAt' => now()]);
            if ($booking->enquiryId) {
                DB::table('TravelEnquiry')->where('accountBookId', $companyId)->where('id', $booking->enquiryId)
                    ->update(['status' => 'WON', 'updatedAt' => now()]);
            }
        }, 3);
        $this->invoiceSync->sync($companyId, $id);

        return ['booking_id' => $id, 'status' => 'CONFIRMED',
            'invoice_error' => DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)->value('financeSyncError')];
    }
}
