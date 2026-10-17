<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use InvalidArgumentException;

/** Builds the MyInvois UBL domain document for a verified eligible self-billing case. */
final class SelfBilledEInvoiceService
{
    /** @param array<string, mixed> $company @param array<string, mixed> $supplier
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function build(array $company, array $supplier, array $lines, string $reference, string $invoiceReceivedAt, ?string $paidAt = null): array
    {
        if (in_array(strtoupper((string) ($supplier['countryCode'] ?? '')), ['MY', 'MYS', 'MALAYSIA'], true)) {
            throw new InvalidArgumentException('Self-billed invoice cannot be used for a Malaysian supplier under this workflow.');
        }
        if (($supplier['eligibleScenario'] ?? null) !== 'IMPORT_OF_SERVICES') {
            throw new InvalidArgumentException('Confirm an eligible MyInvois self-billing scenario before preparing this document.');
        }
        if (trim((string) ($supplier['tin'] ?? '')) === '' || trim((string) ($supplier['name'] ?? '')) === '') {
            throw new InvalidArgumentException('Foreign supplier identity and tax identification are required.');
        }
        if (trim((string) ($company['tin'] ?? '')) === '' || trim((string) ($company['name'] ?? '')) === '' || trim((string) ($company['msicCode'] ?? '')) === '') {
            throw new InvalidArgumentException('Complete the Malaysian issuer TIN, name, and MSIC profile before creating a self-billed invoice.');
        }
        if ($lines === []) {
            throw new InvalidArgumentException('A self-billed invoice requires at least one purchase line.');
        }

        $received = Carbon::parse($invoiceReceivedAt)->startOfDay();
        $paid = $paidAt ? Carbon::parse($paidAt)->startOfDay() : null;
        $triggerDate = $paid && $paid->lessThan($received) ? $paid : $received;
        $submissionDueDate = $triggerDate->copy()->addMonthNoOverflow()->endOfMonth()->toDateString();
        $currency = strtoupper((string) ($company['currency'] ?? 'MYR'));
        $normalizedLines = [];
        $subtotalCents = 0;
        $taxTotalCents = 0;
        foreach ($lines as $index => $line) {
            $lineSubtotal = $this->cents($line['subtotal'] ?? '0.00');
            $lineTax = $this->cents($line['taxAmount'] ?? '0.00');
            $unitPrice = $this->cents($line['unitPrice'] ?? '0.00');
            $quantity = (string) ($line['quantity'] ?? '0');
            if (! preg_match('/^\d{1,12}(?:\.\d{1,4})?$/', $quantity) || bccomp($quantity, '0', 4) <= 0
                || $lineSubtotal < 0 || $lineTax < 0 || ! in_array($line['taxTypeCode'] ?? null, ['01', '02', '03', '04', '05', '06', 'E'], true)) {
                throw new InvalidArgumentException('Purchase line quantity, amounts, or MyInvois tax code are invalid.');
            }
            if (($line['taxTypeCode'] ?? null) === 'E' && trim((string) ($line['exemptionReason'] ?? '')) === '') {
                throw new InvalidArgumentException('An exempt line requires the statutory exemption reason.');
            }
            $subtotalCents += $lineSubtotal;
            $taxTotalCents += $lineTax;
            $normalizedLines[] = [
                'ID' => [['_' => (string) ($index + 1)]],
                'InvoicedQuantity' => [['_' => bcadd($quantity, '0', 4), 'unitCode' => 'C62']],
                'LineExtensionAmount' => [['_' => $this->money($lineSubtotal), 'currencyID' => $currency]],
                'TaxTotal' => [['TaxAmount' => [['_' => $this->money($lineTax), 'currencyID' => $currency]]]],
                'Item' => [['Description' => [['_' => trim((string) ($line['description'] ?? 'Foreign travel service'))]]]],
                'Price' => [['PriceAmount' => [['_' => $this->money($unitPrice), 'currencyID' => $currency]]]],
            ];
        }

        $taxableTotalCents = $subtotalCents + $taxTotalCents;
        $document = [
            'ID' => [['_' => $reference]],
            'IssueDate' => [['_' => now('UTC')->toDateString()]],
            'IssueTime' => [['_' => now('UTC')->format('H:i:s').'Z']],
            'InvoiceTypeCode' => [['_' => '11', 'listVersionID' => '1.0']],
            'DocumentCurrencyCode' => [['_' => $currency]],
            'AccountingSupplierParty' => [['Party' => [['PartyIdentification' => [[['ID' => [['_' => $supplier['tin'], 'schemeID' => 'TIN']]]]], 'PartyName' => [['Name' => [['_' => $supplier['name']]]]]]]]],
            'AccountingCustomerParty' => [['Party' => [['PartyIdentification' => [[['ID' => [['_' => $company['tin'], 'schemeID' => 'TIN']]]]], 'PartyName' => [['Name' => [['_' => $company['name']]]]], 'IndustryClassificationCode' => [['_' => $company['msicCode'], 'name' => $company['businessActivity'] ?? 'Travel agency']]]]]],
            'TaxTotal' => [['TaxAmount' => [['_' => $this->money($taxTotalCents), 'currencyID' => $currency]]]],
            'LegalMonetaryTotal' => [['LineExtensionAmount' => [['_' => $this->money($subtotalCents), 'currencyID' => $currency]],
                'TaxExclusiveAmount' => [['_' => $this->money($subtotalCents), 'currencyID' => $currency]],
                'TaxInclusiveAmount' => [['_' => $this->money($taxableTotalCents), 'currencyID' => $currency]],
                'PayableAmount' => [['_' => $this->money($taxableTotalCents), 'currencyID' => $currency]]]],
            'InvoiceLine' => $normalizedLines,
        ];

        return [
            'myInvoisDocument' => [
                '_D' => 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2',
                '_A' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
                '_B' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
                'Invoice' => [$document],
            ],
            'atlasCompliance' => ['scenario' => 'IMPORT_OF_SERVICES', 'triggerDate' => $triggerDate->toDateString(), 'submitBy' => $submissionDueDate],
        ];
    }

    private function cents(mixed $amount): int
    {
        $amount = (string) $amount;
        if (! preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $amount)) {
            throw new InvalidArgumentException('Invoice values must be non-negative amounts with up to two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function money(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
