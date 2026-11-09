<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use App\Support\DocumentNumber;
use App\Support\RecordAccess;
use Illuminate\Database\Query\JoinClause;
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
        $refunds = RecordAccess::scope($request, DB::table('AtlasBookingRefund as refund'), 'AtlasBookingRefund', 'refund')
            ->join('TravelBooking as booking', function ($join): void {
                $join->on('booking.id', '=', 'refund.bookingId')->on('booking.accountBookId', '=', 'refund.accountBookId');
            })
            ->join('CustomerInvoice as invoice', function ($join): void {
                $join->on('invoice.id', '=', 'refund.invoiceId')->on('invoice.accountBookId', '=', 'refund.accountBookId');
            })
            ->join('Customer as customer', function ($join): void {
                $join->on('customer.id', '=', 'refund.customerId')->on('customer.accountBookId', '=', 'refund.accountBookId');
            })
            ->leftJoin('CreditNote as note', function (JoinClause $join): void {
                $join->on('note.id', '=', 'refund.creditNoteId')->on('note.accountBookId', '=', 'refund.accountBookId');
            })
            ->where('refund.accountBookId', $companyId)->orderByDesc('refund.createdAt')
            ->paginate(25, ['refund.id', 'refund.amount', 'refund.currency', 'refund.status', 'refund.reason',
                'refund.rejectionReason', 'refund.createdAt', 'refund.decidedAt', 'booking.reference as bookingReference',
                'invoice.id as invoiceId', 'invoice.number as invoiceNumber', 'customer.name as customerName',
                'note.number as creditNoteNumber']);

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
                ->leftJoin('AtlasBookingRefund as refund', function ($join): void {
                    $join->on('refund.debitNoteId', '=', 'note.id')->on('refund.accountBookId', '=', 'note.accountBookId');
                })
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

    public function approve(Request $request, string $id, DocumentNumber $numbers, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($companyId, $id, $request, $numbers, $ledger): void {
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
                ->leftJoin('AtlasBookingRefund as other', function ($join): void {
                    $join->on('other.debitNoteId', '=', 'note.id')->on('other.accountBookId', '=', 'note.accountBookId');
                })
                ->where('note.accountBookId', $companyId)->where('note.invoiceId', $invoice->id)
                ->whereNull('other.id')->sum('note.amount');
            $availableCents = GeneralLedgerService::toCents((string) $invoice->paid)
                - GeneralLedgerService::toCents((string) $approved) - GeneralLedgerService::toCents((string) $legacyNotes);
            if ($availableCents < GeneralLedgerService::toCents((string) $refund->amount)) {
                throw ValidationException::withMessages(['refund' => 'The paid invoice amount no longer covers this refund.']);
            }
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $refund->bookingId)->firstOrFail(['reference']);
            $noteId = (string) Str::uuid();
            $now = now();
            $date = now('Asia/Kuala_Lumpur')->toDateString();
            $number = $numbers->next($companyId, 'CN');
            $amountCents = GeneralLedgerService::toCents((string) $refund->amount);
            $reason = trim((string) $refund->reason) ?: 'Approved travel booking refund';
            DB::table('CreditNote')->insert([
                'id' => $noteId, 'accountBookId' => $companyId, 'customerId' => $refund->customerId,
                'invoiceId' => $refund->invoiceId, 'number' => $number, 'date' => $date,
                'reason' => $reason, 'currency' => $refund->currency,
                'subtotal' => GeneralLedgerService::fromCents($amountCents), 'taxTotal' => '0.00',
                'total' => GeneralLedgerService::fromCents($amountCents), 'status' => 'ISSUED',
                'einvoiceStatus' => 'NOT_SUBMITTED',
                'notes' => "Created when refund {$booking->reference} was approved. This credit note does not execute a cash refund.",
                'createdAt' => $now, 'updatedAt' => $now,
            ]);
            DB::table('CreditNoteLine')->insert([
                'id' => (string) Str::uuid(), 'creditNoteId' => $noteId, 'itemId' => null,
                'description' => "Travel booking refund · {$booking->reference}", 'quantity' => '1.0000',
                'unitPrice' => GeneralLedgerService::fromCents($amountCents), 'discount' => '0.00',
                'taxCodeId' => null, 'taxAmount' => '0.00', 'subtotal' => GeneralLedgerService::fromCents($amountCents),
                'total' => GeneralLedgerService::fromCents($amountCents), 'lineNo' => 1,
            ]);
            DB::table('Customer')->where('accountBookId', $companyId)->where('id', $refund->customerId)
                ->increment('outstanding', -GeneralLedgerService::fromCents($amountCents), ['updatedAt' => $now]);
            $this->postRefundCreditNote($companyId, $number, $date, $amountCents, $ledger);
            DB::table('AtlasBookingRefund')->where('id', $id)->update([
                'status' => 'APPROVED', 'creditNoteId' => $noteId, 'decidedById' => $request->user()->id,
                'decidedAt' => $now, 'updatedAt' => $now,
            ]);
        }, 3);

        return redirect()->route('finance.adjustments', ['type' => 'credit'])
            ->with('success', 'Refund approved. A customer credit note was issued; process the cash refund separately.');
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

    private function postRefundCreditNote(string $companyId, string $number, string $date, int $amountCents, GeneralLedgerService $ledger): void
    {
        $year = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('startDate', '<=', $date)
            ->where('endDate', '>=', $date)->where('closed', false)->first();
        $accounts = DB::table('Account')->where('accountBookId', $companyId)->whereIn('code', ['1200', '4000', '4100'])
            ->where('active', true)->get()->keyBy('code');
        if (! $year || ! $accounts->has('1200') || (! $accounts->has('4100') && ! $accounts->has('4000'))) {
            throw ValidationException::withMessages(['refund' => 'An open fiscal year and customer control and sales accounts are required to issue the credit note.']);
        }
        $salesAccount = $accounts->has('4100') ? $accounts['4100'] : $accounts['4000'];
        $ledger->post($companyId, $date, 'Auto-posted from credit note '.$number, $number, [
            ['accountId' => $salesAccount->id, 'debitCents' => $amountCents, 'creditCents' => 0, 'description' => $number],
            ['accountId' => $accounts['1200']->id, 'debitCents' => 0, 'creditCents' => $amountCents, 'description' => $number],
        ]);
    }
}
