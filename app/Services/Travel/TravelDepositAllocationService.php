<?php

namespace App\Services\Travel;

use App\Services\Finance\GeneralLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Applies an existing Travel deposit to a confirmed booking invoice through Finance posting. */
class TravelDepositAllocationService
{
    public function __construct(private GeneralLedgerService $ledger) {}

    /** Apply booking advances to its invoice as soon as Finance creates that invoice. */
    public function allocateBookingAdvances(string $companyId, string $userId, string $bookingId): void
    {
        $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $bookingId)->first();
        if (! $booking || $booking->status !== 'CONFIRMED' || ! $booking->financeInvoiceId) {
            return;
        }

        $deposits = DB::table('TravelUnallocatedDeposit')->where('accountBookId', $companyId)
            ->where('bookingId', $bookingId)->orderBy('date')->orderBy('createdAt')->get();
        foreach ($deposits as $deposit) {
            if (DB::table('TravelDepositAllocation')->where('depositId', $deposit->id)->where('bookingId', $bookingId)->exists()) {
                continue;
            }

            $alreadyAllocated = DB::table('TravelDepositAllocation')->where('depositId', $deposit->id)->sum('amount');
            $availableCents = GeneralLedgerService::toCents((string) $deposit->amount)
                - GeneralLedgerService::toCents((string) $alreadyAllocated);
            $balance = DB::table('CustomerInvoice')->where('accountBookId', $companyId)
                ->where('id', $booking->financeInvoiceId)->value('balance');
            $applyCents = min($availableCents, GeneralLedgerService::toCents((string) ($balance ?? '0')));
            if ($applyCents > 0) {
                $this->allocate($companyId, $userId, $deposit->id, $bookingId, GeneralLedgerService::fromCents($applyCents));
            }
        }
    }

    /** @return array{deposit_id: string, booking_id: string, payment_id: string, invoice_id: string, amount: string} */
    public function allocate(string $companyId, string $userId, string $depositId, string $bookingId, string $amount): array
    {
        return DB::transaction(function () use ($companyId, $userId, $depositId, $bookingId, $amount): array {
            $deposit = DB::table('TravelUnallocatedDeposit')->where('accountBookId', $companyId)->where('id', $depositId)->lockForUpdate()->first();
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $bookingId)->lockForUpdate()->first();
            abort_unless($deposit && $booking && $booking->status === 'CONFIRMED' && $booking->financeInvoiceId, 404);
            if ($deposit->customerId !== $booking->customerId) {
                throw ValidationException::withMessages(['bookingId' => 'Deposit and booking must belong to the same traveller.']);
            }
            if ($deposit->bookingId && $deposit->bookingId !== $booking->id) {
                throw ValidationException::withMessages(['bookingId' => 'A booking advance can only be applied to its original booking.']);
            }
            if (DB::table('TravelDepositAllocation')->where('depositId', $depositId)->where('bookingId', $booking->id)->exists()) {
                throw ValidationException::withMessages(['bookingId' => 'This deposit is already applied to this booking.']);
            }
            $payment = DB::table('CustomerPayment')->where('accountBookId', $companyId)->where('id', $deposit->financePaymentId)->lockForUpdate()->first();
            $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $booking->financeInvoiceId)->lockForUpdate()->first();
            abort_unless($payment && $invoice, 404);
            if ($payment->customerId !== $invoice->customerId || ! $payment->journalId) {
                throw ValidationException::withMessages(['bookingId' => 'Finance customer or original deposit journal is missing.']);
            }
            $amountCents = GeneralLedgerService::toCents($amount);
            $appliedCents = DB::table('CustomerPaymentApplication')->where('paymentId', $payment->id)
                ->pluck('amount')->reduce(fn (int $sum, mixed $value): int => $sum + GeneralLedgerService::toCents((string) $value), 0);
            if ($amountCents > GeneralLedgerService::toCents((string) $payment->amount) - $appliedCents) {
                throw ValidationException::withMessages(['amount' => 'Amount exceeds the remaining deposit credit.']);
            }
            if ($amountCents > GeneralLedgerService::toCents((string) $invoice->balance)) {
                throw ValidationException::withMessages(['amount' => 'Amount exceeds the invoice balance.']);
            }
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
            $journalId = $this->ledger->post($companyId, $now->copy()->timezone('Asia/Kuala_Lumpur')->toDateString(),
                "Apply deposit {$payment->number} to {$invoice->number}", "{$payment->number}/{$invoice->number}", [
                    ['accountId' => $depositAccount->id, 'debitCents' => $amountCents, 'creditCents' => 0, 'description' => "Apply deposit {$payment->number}"],
                    ['accountId' => $receivable->id, 'debitCents' => 0, 'creditCents' => $amountCents, 'description' => "Apply deposit {$payment->number}"],
                ]);
            DB::table('TravelDepositAllocation')->insert(['id' => (string) Str::uuid(), 'depositId' => $depositId,
                'bookingId' => $bookingId, 'financePaymentApplicationId' => $applicationId,
                'amount' => $amountCents / 100, 'journalId' => $journalId, 'createdById' => $userId, 'createdAt' => $now]);

            return ['deposit_id' => $depositId, 'booking_id' => $bookingId, 'payment_id' => $payment->id,
                'invoice_id' => $invoice->id, 'amount' => number_format($amountCents / 100, 2, '.', '')];
        }, 3);
    }
}
