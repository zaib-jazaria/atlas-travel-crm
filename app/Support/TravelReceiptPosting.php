<?php

namespace App\Support;

use App\Services\Finance\GeneralLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TravelReceiptPosting
{
    public function __construct(private DocumentNumber $numbers, private GeneralLedgerService $ledger) {}

    /** Post a receipt atomically to Finance, its journal and the Travel record. */
    public function post(string $companyId, string $financeCustomerId, array $data, string $proofKey, string $proofName, string $proofMime, int $proofSize, ?object $booking = null, ?string $travelerId = null, ?string $createdById = null): string
    {
        return DB::transaction(function () use ($companyId, $financeCustomerId, $data, $proofKey, $proofName, $proofMime, $proofSize, $booking, $travelerId, $createdById): string {
            $reference = $booking ? "ATLAS-PAYMENT:{$booking->reference}:{$data['requestId']}" : "ATLAS-DEPOSIT:{$data['requestId']}";
            $existing = DB::table('CustomerPayment')->where('accountBookId', $companyId)->where('externalReference', $reference)->first();
            if ($existing) {
                return $existing->id;
            }
            $customer = DB::table('Customer')->where('accountBookId', $companyId)->where('id', $financeCustomerId)->first();
            abort_unless($customer, 404);
            $amountCents = GeneralLedgerService::toCents((string) $data['amount']);
            $invoice = null;
            if ($booking) {
                $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $booking->financeInvoiceId)->lockForUpdate()->first();
                abort_unless($invoice, 404);
                if ($invoice->customerId !== $financeCustomerId || $invoice->currency !== 'MYR') {
                    throw ValidationException::withMessages(['payment' => 'The invoice customer or currency does not match this MYR receipt.']);
                }
                if ($amountCents > GeneralLedgerService::toCents((string) $invoice->balance)) {
                    throw ValidationException::withMessages(['amount' => 'Receipt amount exceeds the invoice balance.']);
                }
            }
            $bank = DB::table('Account')->where('accountBookId', $companyId)->where('code', '1100')->first()
                ?? DB::table('Account')->where('accountBookId', $companyId)->where('code', '1000')->first();
            $credit = DB::table('Account')->where('accountBookId', $companyId)
                ->where('code', $booking ? '1200' : '2200')->first();
            if (! $bank || ! $credit) {
                throw ValidationException::withMessages(['payment' => 'Bank/Cash plus Receivable/Deposit accounts are required to post this receipt.']);
            }
            $now = now();
            $paymentId = (string) Str::uuid();
            $number = $this->numbers->next($companyId, 'RCP');
            DB::table('CustomerPayment')->insert(['id' => $paymentId, 'accountBookId' => $companyId,
                'number' => $number, 'externalReference' => $reference, 'customerId' => $financeCustomerId,
                'date' => $data['date'], 'amount' => $amountCents / 100, 'method' => $data['method'],
                'reference' => trim($data['reference'] ?? '') ?: null, 'notes' => trim($data['notes'] ?? '') ?: null,
                'proofStorageKey' => $proofKey, 'proofFileName' => $proofName, 'proofMimeType' => $proofMime,
                'proofSizeBytes' => $proofSize, 'status' => 'POSTED', 'createdAt' => $now, 'updatedAt' => $now]);
            if ($invoice) {
                DB::table('CustomerPaymentApplication')->insert(['id' => (string) Str::uuid(),
                    'paymentId' => $paymentId, 'invoiceId' => $invoice->id, 'amount' => $amountCents / 100,
                    'createdAt' => $now]);
                $paidCents = GeneralLedgerService::toCents((string) $invoice->paid) + $amountCents;
                $totalCents = GeneralLedgerService::toCents((string) $invoice->total);
                DB::table('CustomerInvoice')->where('id', $invoice->id)->update(['paid' => $paidCents / 100,
                    'balance' => ($totalCents - $paidCents) / 100,
                    'status' => $paidCents >= $totalCents ? 'PAID' : 'PARTIAL', 'updatedAt' => $now]);
                DB::table('Customer')->where('accountBookId', $companyId)->where('id', $financeCustomerId)
                    ->decrement('outstanding', $amountCents / 100, ['updatedAt' => $now]);
            }
            $journalId = $this->ledger->post($companyId, $data['date'], "Customer payment {$number} from {$customer->name}", $number, [
                ['accountId' => $bank->id, 'debitCents' => $amountCents, 'creditCents' => 0, 'description' => "Receipt {$number}"],
                ['accountId' => $credit->id, 'debitCents' => 0, 'creditCents' => $amountCents, 'description' => "Receipt {$number}"],
            ]);
            DB::table('CustomerPayment')->where('id', $paymentId)->update(['journalId' => $journalId]);
            $proof = ['proofStorageKey' => $proofKey, 'proofFileName' => $proofName,
                'proofMimeType' => $proofMime, 'proofSizeBytes' => $proofSize];
            if ($booking) {
                DB::table('TravelBookingPayment')->insert(['id' => (string) Str::uuid(), 'bookingId' => $booking->id,
                    'financePaymentId' => $paymentId, 'paymentNumber' => $number, 'amount' => $amountCents / 100,
                    'date' => $data['date'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
                    ...$proof, 'created_by_id' => $createdById, 'created_at' => $now->toDateString(), 'createdAt' => $now]);
            } else {
                DB::table('TravelUnallocatedDeposit')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                    'customerId' => $travelerId, 'financePaymentId' => $paymentId, 'paymentNumber' => $number,
                    'amount' => $amountCents / 100, 'date' => $data['date'], 'method' => $data['method'],
                    'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null,
                    ...$proof, 'created_by_id' => $createdById, 'created_at' => $now->toDateString(), 'createdAt' => $now]);
            }

            return $paymentId;
        }, 3);
    }
}
