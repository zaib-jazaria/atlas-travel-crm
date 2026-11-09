<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class DocumentNumber
{
    /** Allocate a number using the advisory lock and sequence table shared with the existing Finance service. */
    public function next(string $companyId, string $prefix, int $width = 5, ?string $branchId = null, ?string $customNumber = null): string
    {
        if ($branchId !== null && ! DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('id', $branchId)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['branchId' => 'Choose an active branch in this agency.']);
        }
        if ($prefix === 'INV') {
            if ($customNumber !== null && trim($customNumber) !== '') {
                throw ValidationException::withMessages(['documentNumber' => 'Invoice numbers are assigned automatically in INV-YYYYMMDD-01 format.']);
            }

            return $this->nextInvoiceNumber($companyId);
        }
        $configured = DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $companyId)
            ->where('documentType', $prefix)
            ->whereIn('branchKey', array_values(array_unique(array_filter([$branchId, 'DEFAULT']))))
            ->orderByRaw('CASE WHEN '.DB::getQueryGrammar()->wrap('branchKey').' = ? THEN 0 ELSE 1 END', [$branchId ?: 'DEFAULT'])
            ->lockForUpdate()->first();
        if ($customNumber !== null && trim($customNumber) !== '') {
            if (! $configured || ! $configured->editableOnEntry) {
                throw ValidationException::withMessages(['documentNumber' => 'Manual document numbers are disabled for this sequence.']);
            }
            $customNumber = trim($customNumber);
            foreach ($this->sourceTables($prefix) as $table) {
                if (DB::table($table)->where('accountBookId', $companyId)->where('number', $customNumber)->exists()) {
                    throw ValidationException::withMessages(['documentNumber' => 'This document number is already in use.']);
                }
            }
            $sequencePattern = '/^'.preg_quote((string) $configured->prefix, '/').'(?:-\d{4})?-(\d+)'.preg_quote((string) $configured->suffix, '/').'$/';
            if (preg_match($sequencePattern, $customNumber, $matches) === 1) {
                $nextNumber = max((int) $configured->nextNumber, (int) $matches[1] + 1);
                DB::table('AtlasFinanceDocumentNumber')->where('id', $configured->id)->update(['nextNumber' => $nextNumber, 'updatedAt' => now()]);
            }

            return $customNumber;
        }
        if ($configured) {
            $number = (int) $configured->nextNumber;
            if ($number < 1 || $number >= 2147483647) {
                throw new RuntimeException("The {$prefix} document number sequence has reached its limit.");
            }
            DB::table('AtlasFinanceDocumentNumber')->where('id', $configured->id)->update([
                'nextNumber' => $number + 1, 'updatedAt' => now(),
            ]);
            $suffix = str_pad((string) $number, (int) $configured->numberWidth, '0', STR_PAD_LEFT);
            $year = $configured->includeYear ? '-'.now('Asia/Kuala_Lumpur')->format('Y') : '';

            return $configured->prefix.$year.'-'.$suffix.($configured->suffix ?? '');
        }

        $key = $this->fnvKey("{$companyId}|{$prefix}");
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [$key]);
        }
        $sequence = DB::table('document_sequence')->where('accountBookId', $companyId)
            ->where('prefix', $prefix)->lockForUpdate()->first();
        if ($sequence) {
            $number = $sequence->nextValue + 1;
            DB::table('document_sequence')->where('id', $sequence->id)->update(['nextValue' => $number, 'updatedAt' => now()]);
        } else {
            $sources = $this->sourceTables($prefix);
            $highest = 0;
            foreach ($sources as $table) {
                $numbers = DB::table($table)->where('accountBookId', $companyId)
                    ->where('number', 'like', $prefix.'-%')->pluck('number');
                foreach ($numbers as $existingNumber) {
                    if (preg_match('/^'.preg_quote($prefix, '/').'-(\d+)$/', (string) $existingNumber, $matches) === 1) {
                        $highest = max($highest, (int) $matches[1]);
                    }
                }
            }
            $number = $highest + 1;
            DB::table('document_sequence')->insert(['id' => (string) Str::uuid(),
                'accountBookId' => $companyId, 'prefix' => $prefix, 'nextValue' => $number, 'updatedAt' => now()]);
        }

        return $prefix.'-'.str_pad((string) $number, $width, '0', STR_PAD_LEFT);
    }

    private function nextInvoiceNumber(string $companyId): string
    {
        return DB::transaction(function () use ($companyId): string {
            DB::table('AccountBook')->where('id', $companyId)->lockForUpdate()->firstOrFail(['id']);
            $prefix = 'INV-'.now('Asia/Kuala_Lumpur')->format('Ymd');
            $sequence = DB::table('document_sequence')->where('accountBookId', $companyId)
                ->where('prefix', $prefix)->lockForUpdate()->first();
            $highest = (int) ($sequence->nextValue ?? 0);
            $numbers = DB::table('CustomerInvoice')->where('accountBookId', $companyId)
                ->where('number', 'like', $prefix.'-%')->pluck('number');
            foreach ($numbers as $number) {
                if (preg_match('/^'.preg_quote($prefix, '/').'-(\d+)$/', $number, $matches) === 1) {
                    $highest = max($highest, (int) $matches[1]);
                }
            }
            if ($highest >= 2147483646) {
                throw new RuntimeException('The daily invoice number sequence has reached its limit.');
            }
            $next = $highest + 1;
            if ($sequence) {
                DB::table('document_sequence')->where('id', $sequence->id)->update(['nextValue' => $next, 'updatedAt' => now()]);
            } else {
                DB::table('document_sequence')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                    'prefix' => $prefix, 'nextValue' => $next, 'updatedAt' => now()]);
            }

            return $prefix.'-'.str_pad((string) $next, 2, '0', STR_PAD_LEFT);
        }, 3);
    }

    /** @return list<string> */
    private function sourceTables(string $prefix): array
    {
        return match ($prefix) {
            'INV' => ['CustomerInvoice', 'SalesOrder'], 'SINV' => ['SupplierInvoice'], 'JV' => ['JournalEntry'],
            'SO' => ['SalesOrder'], 'PO' => ['PurchaseOrder'], 'CN' => ['CreditNote'], 'DN' => ['DebitNote'],
            'RDN' => ['AtlasBookingRefundDebitNote'],
            'RCP' => ['CustomerPayment'], 'PAY' => ['SupplierPayment'], 'TF' => ['AtlasFundTransfer'],
            'CP', 'CR' => ['AtlasCashTransaction'],
            default => throw new RuntimeException("Unsupported document prefix {$prefix}."),
        };
    }

    private function fnvKey(string $input): string
    {
        $hash = 2166136261;
        foreach (unpack('C*', $input) as $byte) {
            $hash = (($hash ^ $byte) * 16777619) & 0xFFFFFFFF;
        }

        return (string) $hash;
    }
}
