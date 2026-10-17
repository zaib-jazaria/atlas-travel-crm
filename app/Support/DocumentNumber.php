<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class DocumentNumber
{
    /** Allocate a number using the advisory lock and sequence table shared with the existing Finance service. */
    public function next(string $companyId, string $prefix, int $width = 5): string
    {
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
            $sources = match ($prefix) {
                'INV' => ['CustomerInvoice', 'SalesOrder'], 'SINV' => ['SupplierInvoice'], 'JV' => ['JournalEntry'],
                'SO' => ['SalesOrder'], 'PO' => ['PurchaseOrder'],
                'CN' => ['CreditNote'], 'DN' => ['DebitNote'],
                'RCP' => ['CustomerPayment'], 'PAY' => ['SupplierPayment'],
                default => throw new RuntimeException("Unsupported document prefix {$prefix}."),
            };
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

    private function fnvKey(string $input): string
    {
        $hash = 2166136261;
        foreach (unpack('C*', $input) as $byte) {
            $hash = (($hash ^ $byte) * 16777619) & 0xFFFFFFFF;
        }

        return (string) $hash;
    }
}
