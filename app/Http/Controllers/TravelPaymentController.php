<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use App\Support\TravelReceiptPosting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class TravelPaymentController extends Controller
{
    public function __construct(private TravelReceiptPosting $posting) {}

    public function index(Request $request): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $receipts = DB::table('TravelBookingPayment as receipt')->join('TravelBooking as booking', 'booking.id', '=', 'receipt.bookingId')
            ->join('TravelCustomer as customer', function ($join): void {
                $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
            })
            ->where('booking.accountBookId', $companyId)->where('customer.accountBookId', $companyId)
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('booking.salesUserId', $request->user()->id))
            ->leftJoin('User as creator', 'creator.id', '=', 'receipt.created_by_id')
            ->orderByDesc('receipt.createdAt')->limit(100)
            ->get(['receipt.created_at', 'creator.name as createdBy', 'receipt.id', 'receipt.financePaymentId', 'receipt.paymentNumber', 'receipt.amount', 'receipt.date',
                'receipt.method', 'receipt.proofFileName', 'booking.reference as bookingReference', 'customer.name as customerName']);
        $deposits = RecordAccess::scope($request, DB::table('TravelUnallocatedDeposit as deposit'), 'TravelUnallocatedDeposit', 'deposit')->join('TravelCustomer as customer', function ($join): void {
            $join->on('customer.id', '=', 'deposit.customerId')->on('customer.accountBookId', '=', 'deposit.accountBookId');
        })
            ->leftJoin('TravelBooking as booking', function ($join): void {
                $join->on('booking.id', '=', 'deposit.bookingId')->on('booking.accountBookId', '=', 'deposit.accountBookId');
            })
            ->where('deposit.accountBookId', $companyId)->where('customer.accountBookId', $companyId)
            ->leftJoin('User as creator', 'creator.id', '=', 'deposit.created_by_id')
            ->orderByDesc('deposit.createdAt')->limit(100)
            ->get(['deposit.created_at', 'creator.name as createdBy', 'deposit.id', 'deposit.customerId', 'deposit.bookingId',
                'booking.reference as bookingReference', 'deposit.financePaymentId', 'deposit.paymentNumber', 'deposit.amount', 'deposit.date',
                'deposit.method', 'deposit.proofFileName', 'customer.name as customerName']);
        $allocated = DB::table('TravelDepositAllocation')->whereIn('depositId', $deposits->pluck('id'))
            ->groupBy('depositId')->selectRaw('"depositId", SUM(amount) AS allocated')->pluck('allocated', 'depositId');
        $deposits = $deposits->map(fn ($deposit) => [...(array) $deposit,
            'remaining' => round((float) $deposit->amount - (float) ($allocated[$deposit->id] ?? 0), 2)]);
        $invoices = DB::table('TravelBooking as booking')->leftJoin('CustomerInvoice as invoice', function ($join) use ($companyId): void {
            $join->on('invoice.id', '=', 'booking.financeInvoiceId')->where('invoice.accountBookId', '=', $companyId);
        })
            ->join('TravelCustomer as customer', function ($join): void {
                $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
            })
            ->where('booking.accountBookId', $companyId)
            ->where(function ($query): void {
                $query->where(function ($quoted): void {
                    $quoted->where('booking.status', 'QUOTED')->whereNull('booking.financeInvoiceId');
                })->orWhere(function ($confirmed): void {
                    $confirmed->where('booking.status', 'CONFIRMED')
                        ->where(function ($outstanding): void {
                            $outstanding->whereNull('booking.financeInvoiceId')->orWhere('invoice.balance', '>', 0);
                        });
                });
            })
            ->where('customer.accountBookId', $companyId)
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('booking.salesUserId', $request->user()->id))
            ->orderByDesc('booking.createdAt')->limit(200)
            ->select(['booking.id', 'booking.status', 'booking.customerId', 'booking.reference', 'booking.total',
                'invoice.number as invoiceNumber', 'invoice.balance', 'customer.name as customerName'])
            ->selectSub(DB::table('TravelBookingPayment')->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn('bookingId', 'booking.id'), 'receiptTotal')
            ->selectSub(DB::table('TravelUnallocatedDeposit')->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn('bookingId', 'booking.id'), 'advanceTotal')
            ->get()
            ->map(function (object $booking): object {
                $booking->paymentAvailable = $booking->invoiceNumber
                    ? max(0, (float) ($booking->balance ?? 0))
                    : max(0, (float) $booking->total - (float) $booking->receiptTotal - (float) $booking->advanceTotal);

                return $booking;
            });

        $initialBookingId = (string) $request->query('bookingId', '');
        if (! $invoices->contains(fn (object $invoice): bool => $invoice->id === $initialBookingId)) {
            $initialBookingId = '';
        }

        return Inertia::render('Travel/Payments', ['receipts' => $receipts, 'deposits' => $deposits,
            'invoices' => $invoices, 'initialBookingId' => $initialBookingId,
            'canRecord' => $request->attributes->get('atlas.role') !== 'VIEWER',
            'canAllocate' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)]);
    }

    public function deposit(Request $request): RedirectResponse
    {
        $this->authorizeRecord($request);
        $data = $this->validated($request, true);
        $companyId = $request->attributes->get('atlas.company')->id;
        $reference = "ATLAS-DEPOSIT:{$data['requestId']}";
        $existing = DB::table('CustomerPayment')->where('accountBookId', $companyId)->where('externalReference', $reference)->first();
        if ($existing) {
            if ((int) round((float) $existing->amount * 100) !== (int) round((float) $data['amount'] * 100)
                || ! DB::table('TravelUnallocatedDeposit')->where('accountBookId', $companyId)->where('financePaymentId', $existing->id)->exists()) {
                throw ValidationException::withMessages(['requestId' => 'This request ID belongs to a different or incomplete Finance receipt. Contact an administrator.']);
            }

            return back()->with('success', 'This deposit was already recorded.');
        }
        [$proofKey, $proofName, $proofMime, $proofSize] = $this->storeProof($request->file('proof'));
        try {
            DB::transaction(function () use ($companyId, $data, $proofKey, $proofName, $proofMime, $proofSize, $request): void {
                $email = $data['customerEmail'] ? strtolower(trim($data['customerEmail'])) : null;
                $phone = trim($data['customerPhone'] ?? '') ?: null;
                $traveler = $email ? DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('email', $email)->first() : null;
                if (! $traveler && $phone) {
                    $traveler = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('phone', $phone)
                        ->whereRaw('LOWER(name) = ?', [strtolower(trim($data['customerName']))])->first();
                }
                if ($traveler) {
                    DB::table('TravelCustomer')->where('id', $traveler->id)->update(['name' => trim($data['customerName']),
                        'email' => $email ?? $traveler->email, 'phone' => $phone ?? $traveler->phone, 'updatedAt' => now()]);
                    $travelerId = $traveler->id;
                } else {
                    $travelerId = (string) Str::uuid();
                    DB::table('TravelCustomer')->insert(['id' => $travelerId, 'accountBookId' => $companyId,
                        'name' => trim($data['customerName']), 'email' => $email, 'phone' => $phone,
                        'createdAt' => now(), 'updatedAt' => now()]);
                }
                $financeCustomer = DB::table('Customer')->where('accountBookId', $companyId)
                    ->where('externalReference', "ATLAS-TRAVELER:{$travelerId}")->first();
                if (! $financeCustomer && $email) {
                    $financeCustomer = DB::table('Customer')->where('accountBookId', $companyId)->where('email', $email)->first();
                }
                if ($financeCustomer) {
                    $financeCustomerId = $financeCustomer->id;
                } else {
                    $financeCustomerId = (string) Str::uuid();
                    DB::table('Customer')->insert(['id' => $financeCustomerId, 'accountBookId' => $companyId,
                        'code' => 'AT-DEP-'.strtoupper(substr(str_replace('-', '', $financeCustomerId), 0, 12)),
                        'externalReference' => "ATLAS-TRAVELER:{$travelerId}", 'name' => trim($data['customerName']),
                        'email' => $email, 'phone' => $phone, 'country' => 'MY', 'currency' => 'MYR',
                        'creditLimit' => 0, 'outstanding' => 0, 'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);
                }
                $this->posting->post($companyId, $financeCustomerId, $data, $proofKey, $proofName, $proofMime, $proofSize,
                    travelerId: $travelerId, createdById: $request->user()->id);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete('atlas-payment-proofs/'.basename($proofKey));
            throw $exception;
        }
        $this->removeDuplicateProof($companyId, $reference, $proofKey);

        return back()->with('success', 'Deposit recorded in Travel and Finance.');
    }

    public function receipt(Request $request, string $bookingId): RedirectResponse
    {
        $this->authorizeRecord($request);
        $data = $this->validated($request, false);
        $companyId = $request->attributes->get('atlas.company')->id;
        $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $bookingId)
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('salesUserId', $request->user()->id))->firstOrFail();
        if (! in_array($booking->status, ['QUOTED', 'CONFIRMED'], true)) {
            throw ValidationException::withMessages(['payment' => 'Only quoted or confirmed bookings can accept a payment.']);
        }
        $reference = "ATLAS-PAYMENT:{$booking->reference}:{$data['requestId']}";
        $existing = DB::table('CustomerPayment')->where('accountBookId', $companyId)->where('externalReference', $reference)->first();
        if ($existing) {
            if ((int) round((float) $existing->amount * 100) !== (int) round((float) $data['amount'] * 100)
                || (! DB::table('TravelBookingPayment')->where('bookingId', $bookingId)->where('financePaymentId', $existing->id)->exists()
                    && ! DB::table('TravelUnallocatedDeposit')->where('accountBookId', $companyId)->where('bookingId', $bookingId)
                        ->where('financePaymentId', $existing->id)->exists())) {
                throw ValidationException::withMessages(['requestId' => 'This request ID belongs to a different or incomplete Finance receipt. Contact an administrator.']);
            }

            return back()->with('success', 'This receipt was already recorded.');
        }
        $traveler = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $booking->customerId)->firstOrFail();
        $invoice = $booking->status === 'CONFIRMED' && $booking->financeInvoiceId
            ? DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $booking->financeInvoiceId)->firstOrFail()
            : null;
        [$proofKey, $proofName, $proofMime, $proofSize] = $this->storeProof($request->file('proof'));
        try {
            $financeCustomer = $invoice ? null : DB::table('Customer')->where('accountBookId', $companyId)
                ->where('externalReference', "ATLAS-TRAVELER:{$traveler->id}")->first();
            if (! $invoice && ! $financeCustomer && $traveler->email) {
                $financeCustomer = DB::table('Customer')->where('accountBookId', $companyId)->where('email', $traveler->email)->first();
            }
            $paymentId = $this->posting->post($companyId, $invoice?->customerId ?? $financeCustomer?->id, $data,
                $proofKey, $proofName, $proofMime, $proofSize, $booking, $traveler->id, $request->user()->id);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete('atlas-payment-proofs/'.basename($proofKey));
            throw $exception;
        }
        $this->removeDuplicateProof($companyId, $reference, $proofKey);

        $isAdvance = DB::table('TravelUnallocatedDeposit')->where('accountBookId', $companyId)
            ->where('bookingId', $bookingId)->where('financePaymentId', $paymentId)->exists();

        return back()->with('success', $isAdvance
            ? 'Advance payment recorded in Travel and Finance. It will be applied to the booking invoice when that invoice is created.'
            : 'Invoice receipt recorded in Travel and Finance.');
    }

    public function proof(Request $request, string $paymentId): StreamedResponse|BinaryFileResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $receipt = DB::table('TravelBookingPayment as receipt')->join('TravelBooking as booking', 'booking.id', '=', 'receipt.bookingId')
            ->where('booking.accountBookId', $companyId)->where('receipt.financePaymentId', $paymentId)
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('booking.salesUserId', $request->user()->id))
            ->first(['receipt.proofStorageKey', 'receipt.proofFileName', 'receipt.proofMimeType']);
        $proof = $receipt ?: RecordAccess::table($request, 'TravelUnallocatedDeposit')->where('accountBookId', $companyId)
            ->where('financePaymentId', $paymentId)->first(['proofStorageKey', 'proofFileName', 'proofMimeType']);
        abort_unless($proof?->proofStorageKey && $proof->proofFileName, 404);
        $name = basename($proof->proofFileName);
        $key = $proof->proofStorageKey;
        if (str_starts_with($key, 'laravel/') && preg_match('/^laravel\/[a-f0-9-]{36}\.(pdf|png|jpg)$/D', $key)) {
            $path = 'atlas-payment-proofs/'.basename($key);
            abort_unless(Storage::disk('local')->exists($path), 404);

            return Storage::disk('local')->download($path, $name, ['Content-Type' => $proof->proofMimeType ?? 'application/octet-stream']);
        }
        abort_unless(preg_match('/^[a-f0-9-]{36}\.(pdf|png|jpg|jpeg)$/D', $key) === 1, 404);
        $path = rtrim(config('atlas.legacy_upload_dir'), '/').'/atlas-payment-proofs/'.$key;
        abort_unless(is_file($path), 404);

        return response()->download($path, $name, ['Content-Type' => $proof->proofMimeType ?? 'application/octet-stream']);
    }

    private function validated(Request $request, bool $deposit): array
    {
        return $request->validate([
            'requestId' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'method' => ['required', Rule::in(['CASH', 'BANK', 'CHEQUE', 'CARD', 'EFT', 'OTHER'])],
            'reference' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:1000'],
            'customerName' => [$deposit ? 'required' : 'nullable', 'string', 'max:160'],
            'customerEmail' => ['nullable', 'email', 'max:255'], 'customerPhone' => ['nullable', 'string', 'max:40'],
            'proof' => ['required', 'file', 'max:8192', 'mimes:pdf,png,jpg,jpeg'],
        ]);
    }

    private function storeProof(UploadedFile $file): array
    {
        $mime = $file->getMimeType();
        $signature = file_get_contents($file->getRealPath(), false, null, 0, 8);
        $extension = match (true) {
            $mime === 'application/pdf' && str_starts_with($signature, '%PDF-') => 'pdf',
            $mime === 'image/png' && $signature === "\x89PNG\r\n\x1a\n" => 'png',
            $mime === 'image/jpeg' && str_starts_with($signature, "\xff\xd8\xff") => 'jpg',
            default => null,
        };
        if (! $extension) {
            throw ValidationException::withMessages(['proof' => 'Upload a valid PDF, PNG or JPG payment slip.']);
        }
        $filename = (string) Str::uuid().'.'.$extension;
        $stored = Storage::disk('local')->putFileAs('atlas-payment-proofs', $file, $filename);
        if (! $stored) {
            throw ValidationException::withMessages(['proof' => 'Could not store the payment slip.']);
        }

        return ['laravel/'.$filename, Str::limit(basename($file->getClientOriginalName()), 180, ''), $mime, $file->getSize()];
    }

    private function removeDuplicateProof(string $companyId, string $reference, string $proofKey): void
    {
        $saved = DB::table('CustomerPayment')->where('accountBookId', $companyId)->where('externalReference', $reference)->value('proofStorageKey');
        if ($saved !== $proofKey) {
            Storage::disk('local')->delete('atlas-payment-proofs/'.basename($proofKey));
        }
    }

    private function authorizeRecord(Request $request): void
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
    }
}
