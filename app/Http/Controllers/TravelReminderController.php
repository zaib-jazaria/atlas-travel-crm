<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class TravelReminderController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $this->refresh($companyId);
        $reminders = DB::table('TravelReminder')->where('accountBookId', $companyId)->where('status', 'OPEN')
            ->when($request->query('attention') === 'due', fn ($query) => $query->where('dueAt', '<=', now()))
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('assigneeId', $request->user()->id))
            ->orderBy('dueAt')->limit(100)->get();

        return Inertia::render('Travel/Reminders', ['reminders' => $reminders,
            'attention' => $request->query('attention') === 'due' ? 'due' : null,
            'canClose' => $request->attributes->get('atlas.role') !== 'VIEWER']);
    }

    public function close(Request $request, string $id): RedirectResponse
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
        $updated = DB::table('TravelReminder')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('id', $id)->where('status', 'OPEN')
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('assigneeId', $request->user()->id))
            ->update(['status' => 'DONE', 'closedAt' => now(), 'updatedAt' => now()]);
        abort_unless($updated, 404);

        return back()->with('success', 'Reminder closed.');
    }

    public function refresh(string $companyId): void
    {
        $now = now();
        $soon = $now->copy()->addDays(45);
        $pending = [];
        $add = function (string $key, string $kind, string $title, string $detail, string $targetType, string $targetId, ?string $assigneeId, mixed $dueAt) use (&$pending, $companyId, $now): void {
            $pending[$key] = ['id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'key' => $key,
                'kind' => $kind, 'title' => $title, 'detail' => $detail, 'targetType' => $targetType,
                'targetId' => $targetId, 'assigneeId' => $assigneeId, 'dueAt' => $dueAt,
                'status' => 'OPEN', 'createdAt' => $now, 'updatedAt' => $now];
        };
        foreach (DB::table('TravelEnquiry')->where('accountBookId', $companyId)->whereIn('status', ['NEW', 'CONTACTED', 'QUOTED'])
            ->whereNotNull('followUpAt')->where('followUpAt', '<=', $soon)->get(['id', 'customerName', 'requestedDestination', 'reference', 'assignedToUserId', 'followUpAt']) as $enquiry) {
            $add("ENQUIRY:{$enquiry->id}", 'ENQUIRY_FOLLOWUP', "Follow up {$enquiry->customerName}",
                $enquiry->requestedDestination ?? $enquiry->reference, 'ENQUIRY', $enquiry->id, $enquiry->assignedToUserId, $enquiry->followUpAt);
        }
        foreach (DB::table('TravelQuoteRevision as revision')->join('TravelBooking as booking', 'booking.id', '=', 'revision.bookingId')
            ->where('booking.accountBookId', $companyId)->where('booking.status', 'QUOTED')
            ->whereIn('revision.status', ['SENT', 'LINK_READY'])->where('revision.expiresAt', '>', $now)
            ->get(['revision.id', 'revision.version', 'revision.createdAt', 'booking.id as bookingId', 'booking.reference', 'booking.salesUserId']) as $quote) {
            $add("QUOTE:{$quote->id}", 'QUOTE_FOLLOWUP', "Follow up quote {$quote->reference}",
                "Version {$quote->version} awaits customer response", 'BOOKING', $quote->bookingId,
                $quote->salesUserId, Carbon::parse($quote->createdAt)->addDays(2));
        }
        foreach (DB::table('TravelBooking as booking')->join('TravelDeparture as departure', function ($join): void {
            $join->on('departure.id', '=', 'booking.departureId')->on('departure.accountBookId', '=', 'booking.accountBookId');
        })
            ->where('booking.accountBookId', $companyId)->where('booking.status', 'CONFIRMED')
            ->whereBetween('departure.departureDate', [$now->toDateString(), $soon->toDateString()])
            ->get(['booking.id', 'booking.reference', 'booking.travelers', 'booking.salesUserId', 'departure.departureDate']) as $booking) {
            $passengers = DB::table('TravelPassenger')->where('bookingId', $booking->id)->get(['passportChecked', 'visaDocsChecked', 'visaStatus', 'ticketChecked']);
            if ($passengers->count() < $booking->travelers || $passengers->contains(fn ($item) => ! $item->passportChecked || ($item->visaStatus !== 'NOT_REQUIRED' && ! $item->visaDocsChecked) || ! $item->ticketChecked)) {
                $add("DOCS:{$booking->id}", 'DOCUMENTS', "Check passenger documents for {$booking->reference}",
                    "{$passengers->count()}/{$booking->travelers} passengers entered", 'BOOKING', $booking->id,
                    $booking->salesUserId, Carbon::parse($booking->departureDate)->subDays(14));
            }
        }
        foreach (DB::table('TravelBooking as booking')->join('CustomerInvoice as invoice', function ($join): void {
            $join->on('invoice.id', '=', 'booking.financeInvoiceId')->on('invoice.accountBookId', '=', 'booking.accountBookId');
        })
            ->where('booking.accountBookId', $companyId)->where('invoice.accountBookId', $companyId)
            ->where('booking.status', 'CONFIRMED')->where('invoice.balance', '>', 0)->where('invoice.dueDate', '<=', $soon)
            ->get(['invoice.id as invoiceId', 'invoice.number', 'invoice.balance', 'invoice.dueDate', 'booking.id as bookingId', 'booking.salesUserId']) as $invoice) {
            $add("PAYMENT:{$invoice->invoiceId}", 'PAYMENT_DUE', "Collect {$invoice->number}",
                'RM '.number_format((float) $invoice->balance, 2).' outstanding', 'BOOKING', $invoice->bookingId,
                $invoice->salesUserId, Carbon::parse($invoice->dueDate)->subDays(7));
        }
        foreach (DB::table('TourAllotment')->where('accountBookId', $companyId)->where('status', 'ACTIVE')
            ->where('releaseDeadlineDate', '<=', $soon->toDateString())
            ->get(['id', 'supplierName', 'blockedQuantity', 'releasedQuantity', 'releaseDeadlineDate', 'departureId']) as $allotment) {
            foreach ([45, 30, 14] as $days) {
                $dueAt = Carbon::parse($allotment->releaseDeadlineDate)->subDays($days);
                if ($dueAt->lessThanOrEqualTo($now)) {
                    $add("ALLOTMENT:{$allotment->id}:{$days}", 'ALLOTMENT_RELEASE', "Review {$allotment->supplierName} block",
                        "{$days}-day release alert · ".($allotment->blockedQuantity - $allotment->releasedQuantity).' remaining',
                        'DEPARTURE', $allotment->departureId, null, $dueAt);
                }
            }
        }
        DB::transaction(function () use ($companyId, $pending, $now): void {
            if ($pending) {
                DB::table('TravelReminder')->upsert(array_values($pending), ['key'], ['kind', 'title', 'detail', 'targetType', 'targetId', 'assigneeId', 'dueAt', 'updatedAt']);
            }
            $stale = DB::table('TravelReminder')->where('accountBookId', $companyId)->where('status', 'OPEN')
                ->where('kind', '!=', 'QUOTE_RESPONSE')->whereNotIn('key', array_keys($pending));
            $stale->update(['status' => 'RESOLVED', 'closedAt' => $now, 'updatedAt' => $now]);
        });
    }
}
