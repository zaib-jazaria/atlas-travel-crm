<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DepositAllocationController extends Controller
{
    public function store(Request $request, string $depositId, GeneralLedgerService $ledger): RedirectResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $data = $request->validate(['bookingId' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2']]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($request, $companyId, $depositId, $data, $ledger): void {
            $deposit = DB::table('TravelUnallocatedDeposit')->where('accountBookId', $companyId)
                ->where('id', $depositId)->lockForUpdate()->first();
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)
                ->where('id', $data['bookingId'])->first();
            abort_unless($deposit && $booking && $booking->status === 'CONFIRMED' && $booking->financeInvoiceId, 404);
            if ($deposit->customerId !== $booking->customerId) {
                throw ValidationException::withMessages(['bookingId' => 'Deposit and booking must belong to the same traveller.']);
            }
            if (DB::table('TravelDepositAllocation')->where('depositId', $depositId)->where('bookingId', $booking->id)->exists()) {
                throw ValidationException::withMessages(['bookingId' => 'This deposit is already applied to this booking.']);
            }
            $payment = DB::table('CustomerPayment')->where('accountBookId', $companyId)
                ->where('id', $deposit->financePaymentId)->lockForUpdate()->first();
            $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)
                ->where('id', $booking->financeInvoiceId)->lockForUpdate()->first();
            abort_unless($payment && $invoice, 404);
            if ($payment->customerId !== $invoice->customerId || ! $payment->journalId) {
                throw ValidationException::withMessages(['bookingId' => 'Finance customer or original deposit journal is missing.']);
            }
            $amountCents = GeneralLedgerService::toCents((string) $data['amount']);
            $appliedCents = DB::table('CustomerPaymentApplication')->where('paymentId', $payment->id)
                ->pluck('amount')->reduce(fn (int $sum, mixed $amount): int => $sum + GeneralLedgerService::toCents((string) $amount), 0);
            if ($amountCents > GeneralLedgerService::toCents((string) $payment->amount) - $appliedCents) {
                throw ValidationException::withMessages(['amount' => 'Amount exceeds the remaining deposit credit.']);
            }
            if ($amountCents > GeneralLedgerService::toCents((string) $invoice->balance)) {
                throw ValidationException::withMessages(['amount' => 'Amount exceeds the invoice balance.']);
            }
            $today = now('Asia/Kuala_Lumpur')->toDateString();
            $depositAccount = DB::table('Account')->where('accountBookId', $companyId)->where('code', '2200')->first();
            $receivable = DB::table('Account')->where('accountBookId', $companyId)->where('code', '1200')->first();
            if (! $depositAccount || ! $receivable) {
                throw ValidationException::withMessages(['amount' => 'Finance accounts 2200/1200 are required.']);
            }
            $now = now();
            $applicationId = (string) Str::uuid();
            DB::table('CustomerPaymentApplication')->insert(['id' => $applicationId, 'paymentId' => $payment->id,
                'invoiceId' => $invoice->id, 'amount' => $amountCents / 100, 'createdAt' => $now]);
            $paidCents = GeneralLedgerService::toCents((string) $invoice->paid) + $amountCents;
            $totalCents = GeneralLedgerService::toCents((string) $invoice->total);
            DB::table('CustomerInvoice')->where('id', $invoice->id)->update(['paid' => $paidCents / 100,
                'balance' => ($totalCents - $paidCents) / 100, 'status' => $paidCents >= $totalCents ? 'PAID' : 'PARTIAL',
                'updatedAt' => $now]);
            DB::table('Customer')->where('accountBookId', $companyId)->where('id', $invoice->customerId)
                ->decrement('outstanding', $amountCents / 100, ['updatedAt' => $now]);
            $journalId = $ledger->post($companyId, $today, "Apply deposit {$payment->number} to {$invoice->number}",
                "{$payment->number}/{$invoice->number}", [
                    ['accountId' => $depositAccount->id, 'debitCents' => $amountCents, 'creditCents' => 0, 'description' => "Apply deposit {$payment->number}"],
                    ['accountId' => $receivable->id, 'debitCents' => 0, 'creditCents' => $amountCents, 'description' => "Apply deposit {$payment->number}"],
                ]);
            DB::table('TravelDepositAllocation')->insert(['id' => (string) Str::uuid(), 'depositId' => $depositId,
                'bookingId' => $booking->id, 'financePaymentApplicationId' => $applicationId,
                'amount' => $amountCents / 100, 'journalId' => $journalId,
                'createdById' => $request->user()->id, 'createdAt' => $now]);
        }, 3);

        return back()->with('success', 'Deposit applied to the invoice and Finance ledger.');
    }
}
