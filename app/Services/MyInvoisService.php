<?php

namespace App\Services;

use App\Services\Finance\GeneralLedgerService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MyInvoisService
{
    private const BASE_URLS = [
        'SANDBOX' => 'https://preprod-api.myinvois.hasil.gov.my',
        'PRODUCTION' => 'https://api.myinvois.hasil.gov.my',
    ];

    public function submitInvoice(string $companyId, string $invoiceId, string $environment): array
    {
        $invoice = DB::table('CustomerInvoice as i')->join('Customer as c', function ($join): void {
            $join->on('c.id', '=', 'i.customerId')->on('c.accountBookId', '=', 'i.accountBookId');
        })
            ->where('i.accountBookId', $companyId)->where('i.id', $invoiceId)
            ->first(['i.*', 'c.name as buyerName', 'c.taxId as buyerTin', 'c.brn as buyerBrn', 'c.identificationType as buyerIdentificationType', 'c.identificationNumber as buyerIdentificationNumber', 'c.email as buyerEmail', 'c.phone as buyerPhone', 'c.addressLine1 as buyerAddress1', 'c.addressLine2 as buyerAddress2', 'c.city as buyerCity', 'c.state as buyerState', 'c.postalCode as buyerPostcode', 'c.country as buyerCountry']);
        abort_unless($invoice, 404);
        abort_unless($invoice->status === 'ISSUED', 409, 'Only issued invoices can be submitted to MyInvois.');
        abort_unless(strtoupper($invoice->currency) === 'MYR', 422, 'MyInvois submission currently supports MYR invoices only. Foreign-currency conversion has not been verified for this company.');
        $issuedAtUtc = Carbon::parse($invoice->createdAt)->utc();
        abort_if($issuedAtUtc->isFuture() || $issuedAtUtc->diffInSeconds(now('UTC')) > 259200, 422,
            'This invoice is outside MyInvois’ 72-hour issuance window. Atlas uses its recorded creation timestamp as the issue time.');
        abort_unless(Carbon::parse($invoice->date)->toDateString() === $issuedAtUtc->toDateString(), 422,
            'The invoice date does not match its recorded UTC issue date. Correct the invoice date or issue a new compliant invoice before submission.');
        abort_if(GeneralLedgerService::toCents((string) $invoice->paid) > GeneralLedgerService::toCents((string) $invoice->total), 422, 'Invoice prepayment totals are invalid. Reconcile the invoice before MyInvois submission.');

        $config = $this->configuration($companyId, $environment);
        $document = $this->buildInvoice($companyId, $invoice, $config);
        $json = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        abort_if(strlen($json) > 300 * 1024, 422, 'This MyInvois document exceeds the 300 KB document limit.');
        $hash = hash('sha256', $json);
        $submissionId = (string) Str::uuid();
        DB::transaction(function () use ($companyId, $invoiceId, $submissionId, $environment, $hash, $json): void {
            $locked = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $invoiceId)->lockForUpdate()->first(['status', 'einvoiceStatus']);
            abort_unless($locked, 404);
            abort_unless($locked->status === 'ISSUED', 409, 'Only issued invoices can be submitted to MyInvois.');
            $pending = DB::table('EinvoiceSubmission')->where('accountBookId', $companyId)->where('invoiceId', $invoiceId)
                ->where(function ($query): void {
                    $query->whereIn('documentStatus', [1, 2])->orWhere(function ($pendingQuery): void {
                        $pendingQuery->whereNull('documentStatus')->whereNull('errorMessage');
                    });
                })->exists();
            abort_if($pending || in_array($locked->einvoiceStatus, ['PENDING', 'VALID'], true), 409,
                'This invoice already has a pending or valid MyInvois submission. Refresh its status instead of resubmitting.');
            DB::table('EinvoiceSubmission')->insert([
                'id' => $submissionId, 'accountBookId' => $companyId, 'invoiceId' => $invoiceId,
                'documentType' => 'invoice', 'documentVersion' => '1.0', 'format' => 'JSON',
                'environment' => $environment, 'payloadHash' => $hash, 'payload' => $json,
                'attempts' => 1, 'createdAt' => now(), 'updatedAt' => now(),
            ]);
        });

        try {
            $token = $this->accessToken($config, $environment);
            $response = Http::withToken($token)->acceptJson()->asJson()->connectTimeout(5)->timeout(30)
                ->post(self::BASE_URLS[$environment].'/api/v1.0/documentsubmissions/', ['documents' => [[
                    'format' => 'JSON', 'document' => base64_encode($json), 'documentHash' => $hash,
                    'codeNumber' => $invoice->number,
                ]]]);
            abort_unless($response->successful(), 502, 'MyInvois rejected the submission request: '.Str::limit((string) $response->body(), 500));
            $result = $response->json();
            $accepted = $result['acceptedDocuments'] ?? [];
            $rejected = $result['rejectedDocuments'] ?? [];
            $acceptedDoc = collect($accepted)->firstWhere('invoiceCodeNumber', $invoice->number) ?? ($accepted[0] ?? []);
            DB::table('EinvoiceSubmission')->where('id', $submissionId)->update([
                'submissionUid' => $result['submissionUid'] ?? null,
                'acceptedDocuments' => json_encode($accepted), 'rejectedDocuments' => json_encode($rejected),
                'documentStatus' => count($accepted) ? 1 : (count($rejected) ? 3 : null),
                'errorMessage' => count($rejected) ? json_encode($rejected) : null,
                'submittedAt' => now(), 'completedAt' => now(), 'updatedAt' => now(),
            ]);
            DB::table('CustomerInvoice')->where('id', $invoiceId)->where('accountBookId', $companyId)->update([
                'einvoiceStatus' => count($accepted) ? 'PENDING' : 'INVALID',
                'einvoiceUuid' => $acceptedDoc['uuid'] ?? null, 'updatedAt' => now(),
            ]);

            return ['submissionId' => $submissionId, 'status' => count($accepted) ? 'SUBMITTED' : 'INVALID', 'response' => $result];
        } catch (\Throwable $exception) {
            DB::table('EinvoiceSubmission')->where('id', $submissionId)->update([
                'errorMessage' => Str::limit($exception->getMessage(), 2000), 'completedAt' => now(), 'updatedAt' => now(),
            ]);
            throw $exception;
        }
    }

    public function refreshSubmission(string $companyId, string $submissionId): array
    {
        $submission = DB::table('EinvoiceSubmission')->where('id', $submissionId)->where('accountBookId', $companyId)->first();
        abort_unless($submission, 404);
        abort_unless($submission->submissionUid, 409, 'MyInvois has not returned a submission ID yet.');
        $config = $this->configuration($companyId, $submission->environment);
        $token = $this->accessToken($config, $submission->environment);
        $response = Http::withToken($token)->acceptJson()->connectTimeout(5)->timeout(20)
            ->get(self::BASE_URLS[$submission->environment].'/api/v1.0/documentsubmissions/'.rawurlencode($submission->submissionUid), ['pageNo' => 1, 'pageSize' => 100]);
        abort_unless($response->successful(), 502, 'Unable to refresh MyInvois submission status: '.Str::limit((string) $response->body(), 500));
        $result = $response->json();
        $document = collect($result['documentSummary'] ?? $result['documents'] ?? [])->first();
        $status = (int) ($document['status'] ?? 1);
        $statusNames = [1 => 'PENDING', 2 => 'VALID', 3 => 'INVALID', 4 => 'CANCELLED'];
        DB::table('EinvoiceSubmission')->where('id', $submissionId)->update([
            'documentStatus' => $status, 'acceptedDocuments' => json_encode($result),
            'errorMessage' => $status === 3 ? json_encode($document['validationResults'] ?? $result) : null,
            'completedAt' => now(), 'updatedAt' => now(),
        ]);
        if ($submission->invoiceId) {
            DB::table('CustomerInvoice')->where('id', $submission->invoiceId)->where('accountBookId', $companyId)->update([
                'einvoiceStatus' => $statusNames[$status] ?? 'PENDING', 'einvoiceUuid' => $document['uuid'] ?? null,
                'einvoiceLongId' => $document['longId'] ?? null, 'einvoiceValidatedAt' => $status === 2 ? now() : null,
                'updatedAt' => now(),
            ]);
        }

        return ['status' => $statusNames[$status] ?? 'PENDING', 'document' => $document, 'response' => $result];
    }

    public function configuration(string $companyId, string $environment): object
    {
        abort_unless(isset(self::BASE_URLS[$environment]), 422);
        $config = DB::table('EinvoiceConfig')->where('accountBookId', $companyId)->where('environment', $environment)->where('active', true)->first();
        abort_unless($config, 422, 'Configure active MyInvois credentials for this environment first.');
        abort_unless($config->clientId && $config->clientSecret && $config->taxpayerTin && $config->taxpayerName, 422, 'Complete client credentials and issuer identity before use.');

        return $config;
    }

    private function accessToken(object $config, string $environment): string
    {
        $cacheKey = 'myinvois-token:'.$environment.':'.hash('sha256', $config->clientId);
        if ($token = Cache::get($cacheKey)) {
            return $token;
        }
        $secret = $this->decryptSecret($config->clientSecret);
        $response = Http::asForm()->connectTimeout(5)->timeout(15)->post(self::BASE_URLS[$environment].'/connect/token', [
            'grant_type' => 'client_credentials', 'client_id' => $config->clientId,
            'client_secret' => $secret, 'scope' => 'InvoicingAPI',
        ]);
        abort_unless($response->successful() && $response->json('access_token'), 502, 'MyInvois authentication failed. Check environment-specific credentials and access.');

        $token = $response->json('access_token');
        Cache::put($cacheKey, $token, max(60, (int) $response->json('expires_in', 3600) - 120));

        return $token;
    }

    private function decryptSecret(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }

    private function buildInvoice(string $companyId, object $invoice, object $config): array
    {
        $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first();
        $lines = DB::table('CustomerInvoiceLine as l')->leftJoin('TaxCode as t', 't.id', '=', 'l.taxCodeId')
            ->leftJoin('Item as item', 'item.id', '=', 'l.itemId')
            ->where('l.invoiceId', $invoice->id)->orderBy('l.lineNo')
            ->get(['l.*', 't.taxTypeCode', 't.rate as taxRate', 'item.classification as itemClassification']);
        abort_if($lines->isEmpty(), 422, 'An invoice must have at least one line.');
        $errors = [];
        foreach (['tin' => $config->taxpayerTin, 'brn' => $config->taxpayerBrn, 'name' => $config->taxpayerName] as $field => $value) {
            if (! $value) {
                $errors['issuer.'.$field] = 'Complete the issuer identity in MyInvois settings.';
            }
        }
        if (! filled($profile->tin ?? null) || preg_replace('/\s+/', '', (string) $profile->tin) !== preg_replace('/\s+/', '', (string) $config->taxpayerTin)) {
            $errors['issuer.tin'] = 'The MyInvois TIN must match the TIN saved in Atlas Company profile.';
        }
        foreach (['msicCode' => $profile->msicCode ?? null, 'businessActivity' => $profile->businessActivity ?? null,
            'supplierPhone' => $profile->phonePrimary ?? null, 'supplierAddress' => $profile->legalAddress1 ?? $profile->mailingAddress1 ?? null,
            'supplierCity' => $profile->legalCity ?? $profile->mailingCity ?? null, 'supplierState' => $profile->legalState ?? $profile->mailingState ?? null,
            'supplierPostcode' => $profile->legalPostCode ?? $profile->mailingPostCode ?? null] as $field => $value) {
            if (! $value) {
                $errors['issuer.'.$field] = 'Complete the verified company profile fields required by MyInvois.';
            }
        }
        foreach (['buyerTin' => $invoice->buyerTin, 'buyerName' => $invoice->buyerName, 'buyerAddress1' => $invoice->buyerAddress1, 'buyerCity' => $invoice->buyerCity, 'buyerState' => $invoice->buyerState, 'buyerPostcode' => $invoice->buyerPostcode] as $field => $value) {
            if (! $value) {
                $errors['customer.'.$field] = 'Complete the customer details required by MyInvois.';
            }
        }
        if (! $invoice->buyerBrn && (! $invoice->buyerIdentificationType || ! $invoice->buyerIdentificationNumber)) {
            $errors['customer.identification'] = 'Enter the buyer BRN or select and enter the buyer identity type and number.';
        }
        $buyerId = $invoice->buyerBrn ?: $invoice->buyerIdentificationNumber;
        $buyerIdType = $invoice->buyerBrn ? 'BRN' : $invoice->buyerIdentificationType;
        $buyerIdMax = $buyerIdType === 'BRN' ? 20 : 12;
        if ($buyerId && mb_strlen((string) $buyerId) > $buyerIdMax) {
            $errors['customer.identification'] = 'The buyer identification number exceeds the MyInvois length for its type.';
        }
        if (! preg_match('/^\d{5}$/', (string) ($profile->msicCode ?? ''))) {
            $errors['issuer.msicCode'] = 'Enter the company’s five-digit MSIC code.';
        }
        foreach ($lines as $line) {
            if (! preg_match('/^\d{3}$/', (string) ($line->classification ?: $line->itemClassification))) {
                $errors['invoiceLine.'.$line->lineNo.'.classification'] = 'Enter a valid three-digit MyInvois classification for every invoice line.';
            }
            if (! in_array($line->taxTypeCode ?: '06', ['01', '02', '03', '04', '05', '06', 'E'], true)) {
                $errors['invoiceLine.'.$line->lineNo.'.taxTypeCode'] = 'Correct the MyInvois tax type for this invoice line.';
            }
            if (($line->taxTypeCode ?: '06') === 'E') {
                $errors['invoiceLine.'.$line->lineNo.'.taxTypeCode'] = 'Tax-exemption reasons and amounts are not yet captured on Atlas invoice lines, so this exempt line cannot be submitted.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $supplierName = $config->taxpayerName;
        $currency = strtoupper($invoice->currency);
        $supplierAddress = $this->address($profile->legalAddress1 ?: $profile->mailingAddress1, $profile->legalCity ?: $profile->mailingCity, $profile->legalState ?: $profile->mailingState, $profile->legalPostCode ?: $profile->mailingPostCode, $this->countryCode($profile->legalCountry ?: $profile->mailingCountry));
        $buyerAddress = $this->address($invoice->buyerAddress1, $invoice->buyerCity, $invoice->buyerState ?? '', $invoice->buyerPostcode, $this->countryCode($invoice->buyerCountry));
        $taxGroups = $lines->groupBy(fn ($line) => $line->taxTypeCode ?: '06');
        $taxSubtotals = [];
        foreach ($taxGroups as $code => $group) {
            $taxableCents = $group->reduce(fn (int $sum, object $line): int => $sum + GeneralLedgerService::toCents((string) $line->subtotal), 0);
            $groupTaxCents = $group->reduce(fn (int $sum, object $line): int => $sum + GeneralLedgerService::toCents((string) $line->taxAmount), 0);
            $taxSubtotals[] = ['TaxableAmount' => [['_' => GeneralLedgerService::fromCents($taxableCents), 'currencyID' => $currency]],
                'TaxAmount' => [['_' => GeneralLedgerService::fromCents($groupTaxCents), 'currencyID' => $currency]],
                'TaxCategory' => [['ID' => [['_' => $code]], 'TaxScheme' => [['ID' => [['_' => 'OTH', 'schemeID' => 'UN/ECE 5153', 'schemeAgencyID' => '6']]]]]]];
        }
        $ublLines = [];
        foreach ($lines as $index => $line) {
            $taxCode = $line->taxTypeCode ?: '06';
            $taxScheme = ['ID' => [['_' => 'OTH', 'schemeID' => 'UN/ECE 5153', 'schemeAgencyID' => '6']]];
            $taxCategory = [[
                'ID' => [['_' => $taxCode]],
                'Percent' => [['_' => bcadd(bcmul((string) ($line->taxRate ?? '0'), '100', 4), '0', 2)]],
                'TaxScheme' => [$taxScheme],
            ]];
            $ublLine = [
                'ID' => [['_' => (string) ($index + 1)]],
                'InvoicedQuantity' => [['_' => bcadd((string) $line->quantity, '0', 4), 'unitCode' => 'C62']],
                'LineExtensionAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $line->subtotal)), 'currencyID' => $currency]],
                'TaxTotal' => [[
                    'TaxAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $line->taxAmount)), 'currencyID' => $currency]],
                    'TaxSubtotal' => [[
                        'TaxableAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $line->subtotal)), 'currencyID' => $currency]],
                        'TaxAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $line->taxAmount)), 'currencyID' => $currency]],
                        'TaxCategory' => $taxCategory,
                    ]],
                ]],
                'Item' => [[
                    'Description' => [['_' => $line->description]],
                    'CommodityClassification' => [[
                        'ItemClassificationCode' => [['_' => ($line->classification ?: $line->itemClassification), 'listID' => 'CLASS']],
                    ]],
                    'ClassifiedTaxCategory' => $taxCategory,
                ]],
                'Price' => [[
                    'PriceAmount' => [['_' => bcadd((string) $line->unitPrice, '0', 4), 'currencyID' => $currency]],
                ]],
                'ItemPriceExtension' => [[
                    'Amount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $line->subtotal)), 'currencyID' => $currency]],
                ]],
            ];
            if (GeneralLedgerService::toCents((string) $line->discount) > 0) {
                $ublLine['AllowanceCharge'] = [[
                    'ChargeIndicator' => [['_' => false]],
                    'AllowanceChargeReason' => [['_' => 'Line discount']],
                    'Amount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $line->discount)), 'currencyID' => $currency]],
                ]];
            }
            $ublLines[] = $ublLine;
        }
        $party = static fn (string $tin, ?string $brn, string $name, array $address, ?string $email, ?string $phone, ?string $identificationType = null, ?string $identificationNumber = null, ?string $msic = null, ?string $activity = null) => [[
            'Party' => [['PartyIdentification' => array_values(array_filter([
                ['ID' => [['_' => $tin, 'schemeID' => 'TIN']]], $brn ? ['ID' => [['_' => $brn, 'schemeID' => 'BRN']]] : null,
                ($identificationType && $identificationNumber) ? ['ID' => [['_' => $identificationNumber, 'schemeID' => $identificationType]]] : null,
            ])), 'PostalAddress' => [$address], 'PartyName' => [['Name' => [['_' => $name]]]], 'PartyTaxScheme' => [[
                'CompanyID' => [['_' => $tin]], 'TaxScheme' => [['ID' => [['_' => 'OTH', 'schemeID' => 'UN/ECE 5153', 'schemeAgencyID' => '6']]]],
            ]], 'PartyLegalEntity' => [['RegistrationName' => [['_' => $name]]]], 'Contact' => [[
                'ElectronicMail' => [['_' => $email ?? '']], 'Telephone' => [['_' => $phone ?? '']],
            ]], ...($msic ? ['IndustryClassificationCode' => [['_' => $msic, 'name' => $activity ?? '']]] : [])]],
        ]];
        $document = [
            'ID' => [['_' => $invoice->number]], 'IssueDate' => [['_' => $issuedAtUtc->toDateString()]],
            'IssueTime' => [['_' => $issuedAtUtc->format('H:i:s').'Z']],
            'InvoiceTypeCode' => [['_' => '01', 'listVersionID' => '1.0']],
            'DocumentCurrencyCode' => [['_' => $currency]], 'TaxCurrencyCode' => [['_' => 'MYR']],
            'AccountingSupplierParty' => $party($config->taxpayerTin, $config->taxpayerBrn, $supplierName, $supplierAddress, $profile->email ?? null, $profile->phonePrimary ?? null, null, null, $profile->msicCode, $profile->businessActivity),
            'AccountingCustomerParty' => $party($invoice->buyerTin, $invoice->buyerBrn, $invoice->buyerName, $buyerAddress, $invoice->buyerEmail, $invoice->buyerPhone, $invoice->buyerIdentificationType, $invoice->buyerIdentificationNumber),
            ...(GeneralLedgerService::toCents((string) $invoice->paid) > 0 ? ['PrepaidPayment' => [[
                'PaidAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $invoice->paid)), 'currencyID' => $currency]],
            ]]] : []),
            'TaxTotal' => [['TaxAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $invoice->taxTotal)), 'currencyID' => $currency]], 'TaxSubtotal' => $taxSubtotals]],
            'LegalMonetaryTotal' => [[
                'LineExtensionAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $invoice->subtotal)), 'currencyID' => $currency]],
                'TaxExclusiveAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $invoice->subtotal)), 'currencyID' => $currency]],
                'TaxInclusiveAmount' => [['_' => GeneralLedgerService::fromCents(GeneralLedgerService::toCents((string) $invoice->total)), 'currencyID' => $currency]],
                'PayableAmount' => [['_' => GeneralLedgerService::fromCents(max(0, GeneralLedgerService::toCents((string) $invoice->total) - GeneralLedgerService::toCents((string) $invoice->paid))), 'currencyID' => $currency]],
            ]], 'InvoiceLine' => $ublLines,
        ];

        return ['_D' => 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2', '_A' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2', '_B' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2', 'Invoice' => [$document]];
    }

    private function address(string $line, string $city, string $state, string $postcode, string $country): array
    {
        return [
            'AddressLine' => [['Line' => [['_' => $line]]]], 'CityName' => [['_' => $city]],
            'PostalZone' => [['_' => $postcode]], 'CountrySubentityCode' => [['_' => $this->stateCode($state, $country)]],
            'Country' => [['IdentificationCode' => [['_' => $country, 'listID' => 'ISO3166-1', 'listAgencyID' => '6']]]],
        ];
    }

    private function countryCode(?string $country): string
    {
        $codes = ['MY' => 'MYS', 'MALAYSIA' => 'MYS', 'SG' => 'SGP', 'SINGAPORE' => 'SGP', 'ID' => 'IDN', 'INDONESIA' => 'IDN', 'TH' => 'THA', 'THAILAND' => 'THA',
            'US' => 'USA', 'UNITED STATES' => 'USA', 'GB' => 'GBR', 'UNITED KINGDOM' => 'GBR', 'AU' => 'AUS', 'AUSTRALIA' => 'AUS', 'CN' => 'CHN', 'CHINA' => 'CHN',
            'KR' => 'KOR', 'SOUTH KOREA' => 'KOR', 'JP' => 'JPN', 'JAPAN' => 'JPN', 'VN' => 'VNM', 'VIETNAM' => 'VNM', 'IN' => 'IND', 'INDIA' => 'IND',
            'NZ' => 'NZL', 'NEW ZEALAND' => 'NZL', 'SA' => 'SAU', 'SAUDI ARABIA' => 'SAU', 'TR' => 'TUR', 'TURKEY' => 'TUR', 'FR' => 'FRA', 'FRANCE' => 'FRA',
            'IT' => 'ITA', 'ITALY' => 'ITA', 'DE' => 'DEU', 'GERMANY' => 'DEU', 'CH' => 'CHE', 'SWITZERLAND' => 'CHE', 'ES' => 'ESP', 'SPAIN' => 'ESP',
            'NL' => 'NLD', 'NETHERLANDS' => 'NLD', 'PH' => 'PHL', 'PHILIPPINES' => 'PHL', 'TW' => 'TWN', 'TAIWAN' => 'TWN', 'HK' => 'HKG', 'HONG KONG' => 'HKG'];
        $normalized = strtoupper(trim($country ?? 'MY'));
        $code = $codes[$normalized] ?? (preg_match('/^[A-Z]{3}$/', $normalized) ? $normalized : null);
        abort_unless($code, 422, 'Set a valid two- or three-letter country code on the MyInvois party record.');

        return $code;
    }

    private function stateCode(string $state, string $country): string
    {
        if ($country !== 'MYS') {
            return '17';
        }
        $codes = ['JOHOR' => '01', 'KEDAH' => '02', 'KELANTAN' => '03', 'MELAKA' => '04', 'MALACCA' => '04', 'NEGERI SEMBILAN' => '05', 'PAHANG' => '06', 'PULAU PINANG' => '07', 'PENANG' => '07', 'PERAK' => '08', 'PERLIS' => '09', 'SELANGOR' => '10', 'TERENGGANU' => '11', 'SABAH' => '12', 'SARAWAK' => '13', 'KUALA LUMPUR' => '14', 'WILAYAH PERSEKUTUAN KUALA LUMPUR' => '14', 'LABUAN' => '15', 'PUTRAJAYA' => '16'];

        $code = $codes[strtoupper(trim($state))] ?? null;
        abort_unless($code, 422, 'Set a supported Malaysian state on the MyInvois party address.');

        return $code;
    }
}
