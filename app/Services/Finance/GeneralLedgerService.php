<?php

namespace App\Services\Finance;

use App\Support\DocumentNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class GeneralLedgerService
{
    public function __construct(private readonly DocumentNumber $numbers) {}

    public static function toCents(string|int|float $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches) || strlen($matches[1] ?? '') > 16) {
            throw ValidationException::withMessages(['amount' => 'Enter a non-negative amount with no more than two decimal places.']);
        }

        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    public static function toSignedCents(string|int|float $amount): int
    {
        $value = trim((string) $amount);
        $negative = str_starts_with($value, '-');
        $cents = self::toCents($negative ? substr($value, 1) : $value);

        return $negative ? -$cents : $cents;
    }

    public static function toQuantityUnits(string|int|float $quantity): int
    {
        $value = trim((string) $quantity);
        if (! preg_match('/^(\d+)(?:\.(\d{1,4}))?$/', $value, $matches) || strlen($matches[1] ?? '') > 14) {
            throw ValidationException::withMessages(['quantity' => 'Enter a non-negative quantity with no more than four decimal places.']);
        }

        return ((int) $matches[1] * 10000) + (int) str_pad($matches[2] ?? '', 4, '0');
    }

    public static function fromCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        return $sign.intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function fromQuantityUnits(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $absolute = abs($units);

        return $sign.intdiv($absolute, 10000).'.'.str_pad((string) ($absolute % 10000), 4, '0', STR_PAD_LEFT);
    }

    public static function quantityPriceToCents(string|int|float $quantity, string|int|float $unitPrice): int
    {
        $amount = bcmul((string) $quantity, (string) $unitPrice, 8);

        return self::roundDecimalToInteger(bcmul($amount, '100', 8));
    }

    public static function rateOfCents(int $amountCents, string|int|float $rate): int
    {
        return self::roundDecimalToInteger(bcmul((string) $amountCents, (string) $rate, 8));
    }

    public static function proportionCents(int $amountCents, int $partCents, int $wholeCents): int
    {
        if ($wholeCents < 1 || $partCents < 0 || $amountCents < 0) {
            throw ValidationException::withMessages(['amount' => 'The allocation amount is invalid.']);
        }

        $ratio = bcdiv(bcmul((string) $amountCents, (string) $partCents, 8), (string) $wholeCents, 8);

        return self::roundDecimalToInteger($ratio);
    }

    private static function roundDecimalToInteger(string $value): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', $value, $matches) || strlen($matches[1]) > 16) {
            throw ValidationException::withMessages(['amount' => 'The amount exceeds supported currency precision.']);
        }

        $whole = (int) $matches[1];
        if (($matches[2][0] ?? '0') >= '5') {
            if ($whole >= PHP_INT_MAX) {
                throw ValidationException::withMessages(['amount' => 'The amount exceeds supported currency precision.']);
            }
            $whole++;
        }

        return $whole;
    }

    /**
     * Post a balanced journal using integer minor units (cents/sen).
     *
     * @param  list<array{accountId: string, debitCents: int, creditCents: int, description?: ?string}>  $lines
     */
    public function post(string $companyId, string $date, string $description, ?string $reference, array $lines, ?string $branchId = null, ?string $customNumber = null): string
    {
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['lines' => 'A journal must contain at least two lines.']);
        }

        $debitCents = 0;
        $creditCents = 0;
        $accountIds = [];
        foreach ($lines as $index => $line) {
            $debit = $line['debitCents'] ?? -1;
            $credit = $line['creditCents'] ?? -1;
            if (! is_int($debit) || ! is_int($credit) || $debit < 0 || $credit < 0 || (($debit > 0) === ($credit > 0))) {
                throw ValidationException::withMessages(["lines.{$index}" => 'Each journal line must contain a non-negative integer-cent debit or credit, but not both.']);
            }

            if ($debit > PHP_INT_MAX - $debitCents || $credit > PHP_INT_MAX - $creditCents) {
                throw ValidationException::withMessages(['lines' => 'The journal total exceeds the supported currency precision.']);
            }
            $debitCents += $debit;
            $creditCents += $credit;
            $accountIds[] = $line['accountId'];
        }

        if ($debitCents < 1 || $debitCents !== $creditCents) {
            throw ValidationException::withMessages(['lines' => 'Journal debits and credits must balance to the cent.']);
        }

        return DB::transaction(function () use ($companyId, $date, $description, $reference, $lines, $debitCents, $accountIds, $branchId, $customNumber): string {
            $year = DB::table('FiscalYear')->where('accountBookId', $companyId)
                ->where('startDate', '<=', $date)->where('endDate', '>=', $date)
                ->where('closed', false)->lockForUpdate()->first();
            if (! $year) {
                throw ValidationException::withMessages(['date' => 'Select a posting date inside an open fiscal year.']);
            }

            $accounts = DB::table('Account')->where('accountBookId', $companyId)->where('active', true)
                ->whereIn('id', $accountIds)->get(['id'])->keyBy('id');
            if ($accounts->count() !== count(array_unique($accountIds))) {
                throw ValidationException::withMessages(['lines' => 'Every journal line must use an active account from this company.']);
            }

            $now = now();
            $journalId = (string) Str::uuid();
            $number = $this->numbers->next($companyId, 'JV', 4, $branchId, $customNumber);
            DB::table('JournalEntry')->insert([
                'id' => $journalId,
                'accountBookId' => $companyId,
                'number' => $number,
                'fiscalYearId' => $year->id,
                'date' => $date,
                'description' => trim($description),
                'reference' => $reference,
                'status' => 'POSTED',
                'totalDebit' => self::fromCents($debitCents),
                'totalCredit' => self::fromCents($debitCents),
                'createdAt' => $now,
                'updatedAt' => $now,
            ]);

            foreach ($lines as $line) {
                DB::table('JournalLine')->insert([
                    'id' => (string) Str::uuid(),
                    'journalId' => $journalId,
                    'accountId' => $line['accountId'],
                    'description' => $line['description'] ?? null,
                    'debit' => self::fromCents($line['debitCents']),
                    'credit' => self::fromCents($line['creditCents']),
                ]);
            }

            return $journalId;
        }, 3);
    }
}
