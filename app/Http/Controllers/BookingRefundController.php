<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use App\Support\DocumentNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class BookingRefundController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $refunds = DB::table('AtlasBookingRefund as refund')
            ->join('TravelBooking as booking', 'booking.id', '=', 'refund.bookingId')
            ->join('CustomerInvoice as invoice', 'invoice.id', '=', 'refund.invoiceId')
            ->join('Customer as customer', 'customer.id', '=', 'refund.customerId')
            ->leftJoin('AtlasBookingRefundDebitNote as note', 'note.id', '=', 'refund.debitNoteId')
            ->where('refund.accountBookId', $companyId)->orderByDesc('refund.createdAt')
            ->paginate(25, ['refund.id', 'refund.amount', 'refund.currency', 'refund.status', 'refund.reason',
                'refund.rejectionReason', 'refund.createdAt', 'refund.decidedAt', 'booking.reference as bookingReference',
                'invoice.id as invoiceId', 'invoice.number as invoiceNumber', 'customer.name as customerName',
                'note.number as debitNoteNumber']);

        return Inertia::render('Finance/Refunds', ['refunds' => $refunds]);
    }

    public function store(Request $request, string $bookingId): RedirectResponse
    {
        $this->authorizeFinance($request);
        $data = $request->validate([
            'requestId' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999.99'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $amountCents = GeneralLedgerService::toCents((string) $data['amount']);

        DB::transaction(function () use ($companyId, $bookingId, $request, $data, $amountCents): void {
            if (DB::table('AtlasBookingRefund')->where('accountBookId', $companyId)->where('requestId', $data['requestId'])->exists()) {
                return;
            }
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $bookingId)->first();
            abort_unless($booking, 404);
            if ($booking->status !== 'CONFIRMED' || ! $booking->financeInvoiceId) {
                throw ValidationException::withMessages(['amount' => 'A confirmed booking with an invoice is required.']);
            }
            $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)
                ->where('id', $booking->financeInvoiceId)->lockForUpdate()->first();
            abort_unless($invoice && $invoice->status !== 'VOID', 422, 'The booking invoice is unavailable for a refund.');
            $customer = DB::table('Customer')->where('accountBookId', $companyId)->where('id', $invoice->customerId)->first();
            abort_unless($customer, 422, 'The invoice customer was not found in this company.');
            $reserved = DB::table('AtlasBookingRefund')->where('accountBookId', $companyId)
                ->where('invoiceId', $invoice->id)->whereIn('status', ['PENDING', 'APPROVED'])->sum('amount');
            $legacyNotes = DB::table('AtlasBookingRefundDebitNote as note')
                ->leftJoin('AtlasBookingRefund as refund', 'refund.debitNoteId', '=', 'note.id')
                ->where('note.accountBookId', $companyId)->where('note.invoiceId', $invoice->id)
                ->whereNull('refund.id')->sum('note.amount');
            $remainingCents = GeneralLedgerService::toCents((string) $invoice->paid)
                - GeneralLedgerService::toCents((string) $reserved) - GeneralLedgerService::toCents((string) $legacyNotes);
            if ($remainingCents <= 0 || $amountCents > $remainingCents) {
                throw ValidationException::withMessages(['amount' => 'Refund amount exceeds the paid amount available after other refunds.']);
            }
            $now = now();
            DB::table('AtlasBookingRefund')->insert([
                'id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                'bookingId' => $booking->id, 'invoiceId' => $invoice->id, 'customerId' => $customer->id,
                'amount' => GeneralLedgerService::fromCents($amountCents), 'currency' => $invoice->currency,
                'status' => 'PENDING', 'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                'requestId' => $data['requestId'], 'createdById' => $request->user()->id,
                'createdAt' => $now, 'updatedAt' => $now,
            ]);
        }, 3);

        return redirect()->route('finance.refunds.index')->with('success', 'Refund request submitted for approval.');
    }

    public function approve(Request $request, string $id, DocumentNumber $numbers): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($companyId, $id, $request, $numbers): void {
            $refund = DB::table('AtlasBookingRefund')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($refund, 404);
            if ($refund->status !== 'PENDING') {
                throw ValidationException::withMessages(['refund' => 'Only pending refunds can be approved.']);
            }
            $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $refund->invoiceId)->lockForUpdate()->first();
            abort_unless($invoice && $invoice->status !== 'VOID', 422, 'The invoice is unavailable.');
            $approved = DB::table('AtlasBookingRefund')->where('accountBookId', $companyId)
                ->where('invoiceId', $invoice->id)->where('status', 'APPROVED')->sum('amount');
            $legacyNotes = DB::table('AtlasBookingRefundDebitNote as note')
                ->leftJoin('AtlasBookingRefund as other', 'other.debitNoteId', '=', 'note.id')
                ->where('note.accountBookId', $companyId)->where('note.invoiceId', $invoice->id)
                ->whereNull('other.id')->sum('note.amount');
            $availableCents = GeneralLedgerService::toCents((string) $invoice->paid)
                - GeneralLedgerService::toCents((string) $approved) - GeneralLedgerService::toCents((string) $legacyNotes);
            if ($availableCents < GeneralLedgerService::toCents((string) $refund->amount)) {
                throw ValidationException::withMessages(['refund' => 'The paid invoice amount no longer covers this refund.']);
            }
            $noteId = (string) Str::uuid();
            $now = now();
            DB::table('AtlasBookingRefundDebitNote')->insert([
                'id' => $noteId, 'accountBookId' => $companyId, 'bookingId' => $refund->bookingId,
                'invoiceId' => $refund->invoiceId, 'customerId' => $refund->customerId,
                'number' => $numbers->next($companyId, 'RDN'), 'date' => now('Asia/Kuala_Lumpur')->toDateString(),
                'amount' => $refund->amount, 'currency' => $refund->currency, 'status' => 'RECORDED',
                'reason' => $refund->reason, 'requestId' => $refund->requestId,
                'createdById' => $request->user()->id, 'createdAt' => $now, 'updatedAt' => $now,
            ]);
            DB::table('AtlasBookingRefund')->where('id', $id)->update([
                'status' => 'APPROVED', 'debitNoteId' => $noteId, 'decidedById' => $request->user()->id,
                'decidedAt' => $now, 'updatedAt' => $now,
            ]);
        }, 3);

        return redirect()->route('finance.refunds.index')->with('success', 'Refund approved and debit note created.');
    }

    public function reject(Request $request, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $data = $request->validate(['rejectionReason' => ['nullable', 'string', 'max:2000']]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($companyId, $id, $request, $data): void {
            $refund = DB::table('AtlasBookingRefund')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($refund, 404);
            if ($refund->status !== 'PENDING') {
                throw ValidationException::withMessages(['refund' => 'Only pending refunds can be rejected.']);
            }
            $now = now();
            DB::table('AtlasBookingRefund')->where('id', $id)->update([
                'status' => 'REJECTED', 'rejectionReason' => trim((string) ($data['rejectionReason'] ?? '')) ?: null,
                'decidedById' => $request->user()->id, 'decidedAt' => $now, 'updatedAt' => $now,
            ]);
        }, 3);

        return redirect()->route('finance.refunds.index')->with('success', 'Refund rejected.');
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
