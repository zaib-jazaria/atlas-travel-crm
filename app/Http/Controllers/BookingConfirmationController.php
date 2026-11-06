<?php

namespace App\Http\Controllers;

use App\Services\Travel\BookingConfirmationService;
use App\Support\RecordAccess;
use App\Support\TravelInvoiceSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BookingConfirmationController extends Controller
{
    public function __construct(private TravelInvoiceSync $invoiceSync, private BookingConfirmationService $confirmation) {}

    public function confirm(Request $request, string $id): RedirectResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $result = $this->confirmation->confirm($companyId, $request->user()->id, RecordAccess::workflowRole($request), $id);
        $invoiceError = $result['invoice_error'];
        $invoiceId = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)->value('financeInvoiceId');
        if (! $invoiceError && $invoiceId) {
            return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'bookings'])
                ->with('success', 'Booking confirmed and invoice issued.')->with('openInvoiceBookingId', $id);
        }

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'bookings'])->with('openBookingId', $id)->with('success', $invoiceError
            ? 'Booking confirmed. Finance invoice needs attention: '.$invoiceError
            : 'Booking confirmed and Finance invoice posted.');
    }

    public function retryInvoice(Request $request, string $id): RedirectResponse
    {
        abort_unless(in_array(RecordAccess::workflowRole($request), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)->firstOrFail(['status']);
        abort_unless($booking->status === 'CONFIRMED', 422);
        $this->invoiceSync->sync($companyId, $id);
        $invoiceError = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)->value('financeSyncError');
        $invoiceId = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)->value('financeInvoiceId');
        if (! $invoiceError && $invoiceId) {
            return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'bookings'])
                ->with('success', 'Invoice issued.')->with('openInvoiceBookingId', $id);
        }

        return back()->with('success', $invoiceError ? 'Invoice sync needs attention: '.$invoiceError : 'Finance invoice posted.');
    }
}
