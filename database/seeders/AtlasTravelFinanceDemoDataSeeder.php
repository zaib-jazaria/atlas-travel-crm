<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds repeatable, clearly labelled local travel and finance activity for Jan–Oct 2026.
 * All names, contacts, references, and transactions are fictional demonstration data.
 */
final class AtlasTravelFinanceDemoDataSeeder extends Seeder
{
    private const YEAR = 2026;

    /** @var list<array{name: string, destination: string, region: string, days: int, nights: int, price: int, min: int, max: int}> */
    private const PACKAGES = [
        ['name' => 'DEMO Bali Island Escape', 'destination' => 'Bali, Indonesia', 'region' => 'Indonesia', 'days' => 4, 'nights' => 3, 'price' => 2890, 'min' => 2, 'max' => 24],
        ['name' => 'DEMO Bangkok City & Culture', 'destination' => 'Bangkok, Thailand', 'region' => 'Thailand', 'days' => 4, 'nights' => 3, 'price' => 2190, 'min' => 2, 'max' => 24],
        ['name' => 'DEMO Hanoi and Ha Long Bay', 'destination' => 'Hanoi, Vietnam', 'region' => 'Vietnam', 'days' => 5, 'nights' => 4, 'price' => 3290, 'min' => 2, 'max' => 20],
        ['name' => 'DEMO Singapore Family Break', 'destination' => 'Singapore', 'region' => 'Singapore', 'days' => 3, 'nights' => 2, 'price' => 1690, 'min' => 2, 'max' => 18],
        ['name' => 'DEMO Java Heritage Trail', 'destination' => 'Yogyakarta, Indonesia', 'region' => 'Indonesia', 'days' => 5, 'nights' => 4, 'price' => 3590, 'min' => 2, 'max' => 20],
        ['name' => 'DEMO Langkawi Beach Holiday', 'destination' => 'Langkawi, Malaysia', 'region' => 'Malaysia', 'days' => 4, 'nights' => 3, 'price' => 1990, 'min' => 2, 'max' => 24],
    ];

    /** @var list<array{name: string, city: string}> */
    private const CUSTOMERS = [
        ['name' => 'Demo Amina Rahman', 'city' => 'Kuala Lumpur'], ['name' => 'Demo Daniel Lim', 'city' => 'Petaling Jaya'],
        ['name' => 'Demo Kavitha Nair', 'city' => 'Shah Alam'], ['name' => 'Demo Hafiz Ismail', 'city' => 'Johor Bahru'],
        ['name' => 'Demo Mei Tan', 'city' => 'George Town'], ['name' => 'Demo Farah Hassan', 'city' => 'Kota Kinabalu'],
        ['name' => 'Demo Arjun Kumar', 'city' => 'Ipoh'], ['name' => 'Demo Nur Izzati', 'city' => 'Seremban'],
        ['name' => 'Demo Marcus Lee', 'city' => 'Kuching'], ['name' => 'Demo Siti Mariam', 'city' => 'Kuantan'],
        ['name' => 'Demo Jason Ong', 'city' => 'Melaka'], ['name' => 'Demo Nadia Zulkifli', 'city' => 'Putrajaya'],
    ];

    /** @var list<array{name: string, service: string}> */
    private const SUPPLIERS = [
        ['name' => '[DEMO] Nusantara Air Services', 'service' => 'Airline ticketing'],
        ['name' => '[DEMO] Meridian Stay Collection', 'service' => 'Hotel accommodation'],
        ['name' => '[DEMO] Island Route Transport', 'service' => 'Ground transport'],
        ['name' => '[DEMO] Northstar Activities', 'service' => 'Tours and activities'],
        ['name' => '[DEMO] Horizon Travel Insurance', 'service' => 'Travel insurance'],
    ];

    public function run(): void
    {
        if (! app()->environment('local', 'testing', 'Development')) {
            throw new \RuntimeException('Atlas travel and finance demo data may only be seeded in local or testing environments.');
        }

        $owner = DB::table('User')->whereIn('accountBookId', DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->select('id'))->whereRaw('LOWER("email") = ?', ['ariff@jazaria.ai'])->first(['id', 'accountBookId']);
        $company = DB::table('AccountBook')->where('code', 'ATLASLOCAL')->first(['id', 'baseCurrency']);
        $company ??= $owner?->accountBookId ? DB::table('AccountBook')->where('id', $owner->accountBookId)->first(['id', 'baseCurrency']) : null;
        if (! $company || ! $owner) {
            throw new \RuntimeException('Seed the local company and admin user before seeding Atlas travel and finance demo data.');
        }

        DB::transaction(function () use ($company, $owner): void {
            $companyId = $company->id;
            $userId = $owner->id;
            $now = CarbonImmutable::create(self::YEAR, 1, 1, 9, 0, 0, 'Asia/Kuala_Lumpur');
            $accounts = $this->ensureLedgerAccounts($companyId, $company->baseCurrency, $now);
            $banks = $this->seedCashAndBankAccounts($companyId, $company->baseCurrency, $now);
            $fiscalYearId = $this->ensureFiscalYear($companyId, $now);
            $customers = $this->seedCustomers($companyId, $now);
            $travelCustomers = $this->seedTravelCustomers($companyId, $now);
            $suppliers = $this->seedSuppliers($companyId, $now);
            $packages = $this->seedPackages($companyId, $now);
            $this->seedTravelActivity($companyId, $userId, $fiscalYearId, $customers, $travelCustomers, $suppliers, $packages, $accounts, $banks, $now);
            $this->seedBankReconciliations($companyId, $userId, $banks, $accounts, $now);
        }, 3);

        $this->command?->info('Seeded fictional Travel and Finance demo records for January–October 2026. Demo rows use DEMO26 references and clearly labelled names.');
    }

    /** @return array<string, string> account code => account id */
    private function ensureLedgerAccounts(string $companyId, string $currency, CarbonImmutable $now): array
    {
        $definitions = [
            '1000' => ['Cash on hand', 'ASSET'], '1010' => ['Operating bank account', 'ASSET'], '1020' => ['Demo savings bank account', 'ASSET'],
            '1200' => ['Accounts receivable', 'ASSET'], '2000' => ['Accounts payable', 'LIABILITY'],
            '2200' => ['Customer deposits', 'LIABILITY'],
            '4000' => ['Travel sales revenue', 'REVENUE'], '5000' => ['Cost of sales', 'EXPENSE'], '5100' => ['Office and operating expenses', 'EXPENSE'],
        ];
        $accounts = [];
        foreach ($definitions as $code => [$name, $type]) {
            $existing = DB::table('Account')->where('accountBookId', $companyId)->where('code', $code)->first(['id']);
            $id = $existing?->id ?? $this->demoUuid('account:'.$code);
            $values = ['accountBookId' => $companyId, 'code' => $code, 'name' => $name, 'type' => $type, 'currency' => $currency, 'active' => true, 'updatedAt' => $now];
            if (! $existing) {
                $this->upsert('Account', ['id' => $id, ...$values, 'parentId' => null, 'taxCodeId' => null, 'createdAt' => $now]);
            }
            $accounts[$code] = $id;
        }

        return $accounts;
    }

    /** @return array{cash: object, primary: object, secondary: object} */
    private function seedCashAndBankAccounts(string $companyId, string $currency, CarbonImmutable $now): array
    {
        $definitions = [
            'cash' => ['name' => '[DEMO] Cash on hand', 'bankName' => 'Cash', 'accountNumber' => 'DEMO-CASH-2026', 'glAccountCode' => '1000', 'openingBalance' => '2500.00'],
            'primary' => ['name' => '[DEMO] Public Bank Current', 'bankName' => 'Public Bank (Demo)', 'accountNumber' => 'DEMO-PB-0001', 'glAccountCode' => '1010', 'openingBalance' => '28000.00'],
            'secondary' => ['name' => '[DEMO] Maybank Operations', 'bankName' => 'Maybank (Demo)', 'accountNumber' => 'DEMO-MB-0002', 'glAccountCode' => '1020', 'openingBalance' => '14500.00'],
        ];
        $accounts = [];
        foreach ($definitions as $key => $definition) {
            $existing = DB::table('BankAccount')->where('accountBookId', $companyId)->where('name', $definition['name'])->first(['id']);
            $id = $existing?->id ?? $this->demoUuid('bank-account:'.$key);
            $values = ['accountBookId' => $companyId, ...$definition, 'currency' => $currency, 'active' => true, 'updatedAt' => $now];
            if ($existing) {
                DB::table('BankAccount')->where('id', $id)->update($values);
            } else {
                $this->upsert('BankAccount', ['id' => $id, ...$values, 'createdAt' => $now]);
            }
            $accounts[$key] = DB::table('BankAccount')->where('id', $id)->first();
        }

        return $accounts;
    }

    private function ensureFiscalYear(string $companyId, CarbonImmutable $now): string
    {
        $existing = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('year', self::YEAR)->first(['id']);
        if ($existing) {
            return $existing->id;
        }

        $id = $this->demoUuid('fiscal-year:'.self::YEAR);
        $this->upsert('FiscalYear', ['id' => $id, 'accountBookId' => $companyId, 'year' => self::YEAR, 'startDate' => $now->startOfYear(), 'endDate' => $now->endOfYear(), 'closed' => false]);

        return $id;
    }

    /** @return list<array{id: string, name: string, city: string}> */
    private function seedCustomers(string $companyId, CarbonImmutable $now): array
    {
        $customers = [];
        foreach (self::CUSTOMERS as $index => $customer) {
            $serial = $index + 1;
            $code = 'DEMO26-C'.str_pad((string) $serial, 3, '0', STR_PAD_LEFT);
            $existing = DB::table('Customer')->where('accountBookId', $companyId)->where('code', $code)->first(['id']);
            $id = $existing?->id ?? $this->demoUuid('customer:'.$code);
            $values = [
                'accountBookId' => $companyId, 'code' => $code, 'externalReference' => $code,
                'name' => '[DEMO] '.$customer['name'], 'email' => 'travel.customer'.str_pad((string) $serial, 2, '0', STR_PAD_LEFT).'@example.test',
                'phone' => '+60 00 000 00'.str_pad((string) $serial, 2, '0', STR_PAD_LEFT), 'taxId' => null, 'brn' => null,
                'identificationType' => null, 'identificationNumber' => null, 'addressLine1' => 'Demo address '.$serial,
                'addressLine2' => 'Demo district', 'city' => $customer['city'], 'state' => 'Malaysia', 'postalCode' => '00000',
                'country' => 'MY', 'currency' => 'MYR', 'creditLimit' => $this->money(15000), 'active' => true, 'updatedAt' => $now,
            ];
            $this->upsert('Customer', ['id' => $id, ...$values, 'createdAt' => $now]);
            $customers[] = ['id' => $id, 'name' => '[DEMO] '.$customer['name'], 'city' => $customer['city']];
        }

        return $customers;
    }

    /** @return list<array{id: string, name: string}> */
    private function seedTravelCustomers(string $companyId, CarbonImmutable $now): array
    {
        $customers = [];
        foreach (self::CUSTOMERS as $index => $customer) {
            $serial = $index + 1;
            $id = $this->demoUuid('travel-customer:'.$serial);
            $values = [
                'accountBookId' => $companyId, 'name' => '[DEMO] '.$customer['name'],
                'email' => 'travel.customer'.str_pad((string) $serial, 2, '0', STR_PAD_LEFT).'@example.test',
                'phone' => '+60 00 000 00'.str_pad((string) $serial, 2, '0', STR_PAD_LEFT),
                'notes' => 'DEMO SAMPLE CUSTOMER · fictional data for local training', 'updatedAt' => $now,
            ];
            $this->upsert('TravelCustomer', ['id' => $id, ...$values, 'createdAt' => $now]);
            $customers[] = ['id' => $id, 'name' => '[DEMO] '.$customer['name']];
        }

        return $customers;
    }

    /** @return list<array{id: string, name: string, service: string}> */
    private function seedSuppliers(string $companyId, CarbonImmutable $now): array
    {
        $suppliers = [];
        foreach (self::SUPPLIERS as $index => $supplier) {
            $serial = $index + 1;
            $code = 'DEMO26-S'.str_pad((string) $serial, 3, '0', STR_PAD_LEFT);
            $existing = DB::table('Supplier')->where('accountBookId', $companyId)->where('code', $code)->first(['id']);
            $id = $existing?->id ?? $this->demoUuid('supplier:'.$code);
            $values = [
                'accountBookId' => $companyId, 'code' => $code, 'name' => $supplier['name'],
                'email' => 'accounts.supplier'.str_pad((string) $serial, 2, '0', STR_PAD_LEFT).'@example.test',
                'phone' => '+60 00 000 01'.str_pad((string) $serial, 2, '0', STR_PAD_LEFT),
                'taxId' => null, 'brn' => null, 'addressLine1' => 'Demo supplier address '.$serial, 'addressLine2' => null,
                'city' => ['Kuala Lumpur', 'Petaling Jaya', 'Johor Bahru', 'George Town', 'Shah Alam'][$index],
                'state' => 'Malaysia', 'postalCode' => '00000', 'country' => 'MY', 'currency' => 'MYR', 'active' => true, 'updatedAt' => $now,
            ];
            $this->upsert('Supplier', ['id' => $id, ...$values, 'createdAt' => $now]);
            $suppliers[] = ['id' => $id, 'name' => $supplier['name'], 'service' => $supplier['service']];
        }

        return $suppliers;
    }

    /** @return list<array{id: string, code: string, name: string, destination: string, days: int, nights: int, price: float, min: int, max: int}> */
    private function seedPackages(string $companyId, CarbonImmutable $now): array
    {
        $packages = [];
        foreach (self::PACKAGES as $index => $package) {
            $serial = $index + 1;
            $code = 'DEMO26-PKG-'.str_pad((string) $serial, 2, '0', STR_PAD_LEFT);
            $id = $this->demoUuid('package:'.$code);
            $this->upsert('TravelPackage', [
                'id' => $id, 'accountBookId' => $companyId, 'code' => $code, 'name' => $package['name'],
                'destination' => $package['destination'], 'region' => $package['region'], 'durationDays' => $package['days'],
                'durationNights' => $package['nights'], 'currency' => 'MYR', 'listPrice' => $this->money($package['price']),
                'promoPrice' => null, 'defaultMinPax' => $package['min'], 'defaultMaxPax' => $package['max'],
                'commissionType' => 'PERCENT', 'commissionValue' => '5.0000', 'commissionUnit' => 'PER_BOOKING',
                'specialRequirements' => 'DEMO SAMPLE package for local workflow practice only.', 'sourceUrl' => null,
                'sourceCheckedAt' => null, 'active' => true, 'createdAt' => $now, 'updatedAt' => $now,
            ]);
            foreach ([
                ['FLIGHT', 'Return airfare', round($package['price'] * .34, 2)],
                ['LAND', 'Accommodation and local transport', round($package['price'] * .48, 2)],
                ['INSURANCE', 'Travel insurance', round($package['price'] * .04, 2)],
                ['OTHER', 'Tour coordination and activities', round($package['price'] * .14, 2)],
            ] as $componentIndex => [$type, $description, $unitPrice]) {
                $this->upsert('TravelPackageInvoiceComponent', [
                    'id' => $this->demoUuid('package-component:'.$code.':'.$componentIndex), 'accountBookId' => $companyId,
                    'packageId' => $id, 'type' => $type, 'description' => '[DEMO] '.$description,
                    'unitListPrice' => $this->money($unitPrice), 'sortOrder' => $componentIndex + 1, 'createdAt' => $now, 'updatedAt' => $now,
                ]);
            }

            $itinerary = [
                ['Arrival and welcome', 'Meet the group, transfer to the hotel, and enjoy a guided orientation.', 'Dinner'],
                ['Local highlights', 'Visit a signature cultural site with a local guide; free time in the afternoon.', 'Breakfast, Lunch'],
                ['Nature and market', 'Take a scenic day excursion and browse a local market before returning to the hotel.', 'Breakfast, Lunch'],
                ['Departure', 'Breakfast, hotel check-out, and transfer to the airport.', 'Breakfast'],
            ];
            for ($day = 1; $day <= $package['days']; $day++) {
                [$title, $description, $meals] = $itinerary[min($day - 1, count($itinerary) - 1)];
                $this->upsert('TravelItineraryDay', [
                    'id' => $this->demoUuid('itinerary:'.$code.':'.$day), 'packageId' => $id, 'dayNumber' => $day,
                    'title' => '[DEMO] Day '.$day.' · '.$title, 'description' => $description.' DEMO SAMPLE itinerary.',
                    'meals' => $meals, 'createdAt' => $now, 'updatedAt' => $now,
                ]);
            }
            $packages[] = ['id' => $id, 'code' => $code, 'name' => $package['name'], 'destination' => $package['destination'], 'days' => $package['days'], 'nights' => $package['nights'], 'price' => (float) $package['price'], 'min' => $package['min'], 'max' => $package['max']];
        }

        return $packages;
    }

    /** @param list<array{id: string, name: string, service: string}> $suppliers */
    private function createTourCostsAndAllotments(string $companyId, string $departureId, array $suppliers, int $serial, int $travelers, CarbonImmutable $departureDate, CarbonImmutable $now): void
    {
        $sheetId = $this->demoUuid('tour-cost-sheet:'.$serial);
        $this->upsert('TourCostSheet', [
            'id' => $sheetId, 'accountBookId' => $companyId, 'departureId' => $departureId,
            'sellingCurrency' => 'MYR', 'notes' => 'DEMO SAMPLE cost plan; supplier amounts are fictional.',
            'createdAt' => $now, 'updatedAt' => $now,
        ]);
        $components = [
            ['AIR', 'Air ticket block', 1180, 'PER_PAX', 1],
            ['HOTEL', 'Hotel room allocation', 720, 'PER_PAX', max(1, (int) ceil($travelers / 2))],
            ['TRANSPORT', 'Airport and local transfers', 280, 'FIXED', 1],
            ['LAND', 'Guide and activities', 190, 'PER_PAX', $travelers],
        ];
        foreach ($components as $index => [$type, $name, $unitCost, $basis, $quantity]) {
            $supplier = $suppliers[($serial + $index - 1) % count($suppliers)];
            $componentId = $this->demoUuid('tour-cost-component:'.$serial.':'.$index);
            $this->upsert('TourCostComponent', [
                'id' => $componentId, 'costSheetId' => $sheetId, 'type' => $type,
                'name' => '[DEMO] '.$name, 'supplierName' => $supplier['name'], 'costBasis' => $basis,
                'quantity' => $this->money($quantity), 'originalCurrency' => 'MYR', 'unitCostOriginal' => $this->money($unitCost),
                'lockedFxRate' => '1.00000000', 'currentFxRate' => '1.00000000', 'fxCheckedAt' => $now,
                'notes' => 'Fictional planning estimate for local demonstration.', 'createdAt' => $now, 'updatedAt' => $now,
            ]);
        }
        foreach ([
            ['AIR', 'Nusantara Air Services', max(20, $travelers + 2), 500],
            ['HOTEL', 'Meridian Stay Collection', max(12, (int) ceil($travelers / 2) + 2), 350],
        ] as $index => [$type, $supplierName, $blocked, $deposit]) {
            $deadline = $departureDate->subDays(14);
            $status = $departureDate->lessThanOrEqualTo($now) ? 'FINALIZED' : 'ACTIVE';
            $this->upsert('TourAllotment', [
                'id' => $this->demoUuid('tour-allotment:'.$serial.':'.$index), 'accountBookId' => $companyId,
                'departureId' => $departureId, 'type' => $type, 'supplierName' => '[DEMO] '.$supplierName,
                'reference' => 'DEMO26-ALLOT-'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT).'-'.($index + 1),
                'blockedQuantity' => $blocked, 'releasedQuantity' => $departureDate->lessThanOrEqualTo($now) ? max(0, $blocked - $travelers) : 0,
                'depositCurrency' => 'MYR', 'depositAmount' => $this->money($deposit),
                'materializationDate' => $departureDate->subDays(30)->toDateString(), 'releaseDeadlineDate' => $deadline->toDateString(),
                'status' => $status, 'notes' => 'DEMO SAMPLE allotment; not a live reservation.', 'createdAt' => $now, 'updatedAt' => $now,
            ]);
        }
    }

    /** @param list<array{id: string, name: string, city: string}> $customers @param list<array{id: string, name: string}> $travelCustomers @param list<array{id: string, name: string, service: string}> $suppliers @param list<array<string, mixed>> $packages @param array<string, string> $accounts @param array{cash: object, primary: object, secondary: object} $banks */
    private function seedTravelActivity(string $companyId, string $userId, string $fiscalYearId, array $customers, array $travelCustomers, array $suppliers, array $packages, array $accounts, array $banks, CarbonImmutable $now): void
    {
        $bookingSerial = 0;
        $invoiceSerial = 0;
        $receiptSerial = 0;

        for ($month = 1; $month <= 10; $month++) {
            $monthDate = CarbonImmutable::create(self::YEAR, $month, 1, 9, 0, 0, 'Asia/Kuala_Lumpur');
            for ($slot = 0; $slot < 3; $slot++) {
                $bookingSerial++;
                $customerIndex = ($bookingSerial - 1) % count($customers);
                $packageIndex = ($month + $slot - 1) % count($packages);
                $package = $packages[$packageIndex];
                $travelDate = $monthDate->setDay([1, 6, 11][$slot]);
                $departureDate = $travelDate->addDays(9);
                $returnDate = $departureDate->addDays($package['days'] - 1);
                $bookingAt = $travelDate->setTime(10 + $slot, 15);
                $status = $slot < 2 ? 'CONFIRMED' : 'QUOTED';
                $travelers = 1 + (($bookingSerial + $slot) % 4);
                $unitPrice = $package['price'];
                $discount = $slot === 1 ? 50.0 : 0.0;
                $total = round(($unitPrice - $discount) * $travelers, 2);
                $departureId = $this->demoUuid('departure:'.$bookingSerial);
                $bookingId = $this->demoUuid('booking:'.$bookingSerial);
                $enquiryId = $this->demoUuid('enquiry:'.$bookingSerial);
                $bookingNumber = 'DEMO26-BK-'.str_pad((string) $bookingSerial, 4, '0', STR_PAD_LEFT);
                $enquiryNumber = 'DEMO26-EN-'.str_pad((string) $bookingSerial, 4, '0', STR_PAD_LEFT);
                $this->upsert('TravelEnquiry', [
                    'id' => $enquiryId, 'accountBookId' => $companyId, 'reference' => $enquiryNumber,
                    'customerName' => $customers[$customerIndex]['name'], 'email' => 'travel.customer'.str_pad((string) ($customerIndex + 1), 2, '0', STR_PAD_LEFT).'@example.test',
                    'phone' => '+60 00 000 00'.str_pad((string) ($customerIndex + 1), 2, '0', STR_PAD_LEFT), 'source' => ['Website', 'Referral', 'WhatsApp'][$bookingSerial % 3],
                    'requestedDestination' => $package['destination'], 'requestedTravelDate' => $departureDate->toDateString(), 'travelers' => $travelers,
                    'notes' => 'DEMO SAMPLE enquiry for '.$package['name'].'. No real customer information.',
                    'followUpAt' => $status === 'QUOTED' ? $bookingAt->addDays(3) : null,
                    'status' => $status === 'CONFIRMED' ? 'WON' : 'QUOTED', 'assignedToUserId' => $userId,
                    'createdAt' => $bookingAt->subDays(2), 'updatedAt' => $bookingAt,
                ]);
                $departureStatus = $returnDate->lessThanOrEqualTo($now) ? 'COMPLETED' : 'OPEN';
                $this->upsert('TravelDeparture', [
                    'id' => $departureId, 'accountBookId' => $companyId, 'packageId' => $package['id'],
                    'departureDate' => $departureDate->toDateString(), 'returnDate' => $returnDate->toDateString(),
                    'minimumPax' => $package['min'], 'maximumPax' => $package['max'], 'status' => $departureStatus,
                    'instructions' => 'DEMO SAMPLE departure. Confirm supplier availability before real-world use.', 'createdAt' => $bookingAt, 'updatedAt' => $bookingAt,
                ]);
                $roomId = $this->demoUuid('room:'.$bookingSerial);
                $this->upsert('TravelRoom', [
                    'id' => $roomId, 'departureId' => $departureId, 'label' => '[DEMO] Room 1', 'capacity' => max(2, $travelers),
                    'type' => $travelers > 2 ? 'Family' : 'Twin', 'notes' => 'Fictional room assignment for demo booking '.$bookingNumber,
                    'createdAt' => $bookingAt, 'updatedAt' => $bookingAt,
                ]);
                $this->createTourCostsAndAllotments($companyId, $departureId, $suppliers, $bookingSerial, $travelers, $departureDate, $now);

                $commission = round($total * .05, 2);
                $this->upsert('TravelBooking', [
                    'id' => $bookingId, 'accountBookId' => $companyId, 'reference' => $bookingNumber,
                    'customerId' => $travelCustomers[$customerIndex]['id'], 'packageId' => $package['id'], 'departureId' => $departureId,
                    'requestedDepartureDate' => $departureDate->toDateString(), 'enquiryId' => $enquiryId, 'salesUserId' => $userId,
                    'status' => $status, 'travelers' => $travelers, 'listUnitPrice' => $this->money($unitPrice),
                    'discountPerTraveler' => $this->money($discount), 'extraItems' => json_encode([], JSON_THROW_ON_ERROR), 'total' => $this->money($total),
                    'commissionType' => 'PERCENT', 'commissionValue' => '5.0000', 'commissionUnit' => 'PER_BOOKING',
                    'commissionAmount' => $this->money($commission), 'commissionStatus' => $status === 'CONFIRMED' ? 'APPROVED' : 'PENDING',
                    'financeInvoiceId' => null, 'financeInvoiceNumber' => null, 'financeSyncError' => null, 'createdAt' => $bookingAt, 'updatedAt' => $bookingAt,
                ]);

                for ($pax = 1; $pax <= $travelers; $pax++) {
                    $this->upsert('TravelPassenger', [
                        'id' => $this->demoUuid('passenger:'.$bookingSerial.':'.$pax), 'bookingId' => $bookingId,
                        'fullName' => '[DEMO] Passenger '.$bookingSerial.'-'.$pax, 'category' => $pax === $travelers && $travelers > 2 ? 'CHILD' : 'ADULT',
                        'gender' => null, 'dateOfBirth' => null, 'nationality' => 'MY', 'visaStatus' => 'NOT_REQUIRED',
                        'passportChecked' => $departureStatus === 'COMPLETED', 'visaDocsChecked' => true, 'ticketChecked' => $status === 'CONFIRMED',
                        'notes' => 'Fictional passenger record for local demo; no passport data.', 'roomId' => $roomId,
                        'createdAt' => $bookingAt, 'updatedAt' => $bookingAt,
                    ]);
                }

                if ($status !== 'CONFIRMED') {
                    continue;
                }

                $invoiceSerial++;
                $invoiceNumber = 'DEMO26-CI-'.str_pad((string) $invoiceSerial, 4, '0', STR_PAD_LEFT);
                $invoiceId = $this->demoUuid('customer-invoice:'.$invoiceSerial);
                $invoiceDate = $bookingAt->toDateString();
                $dueDate = $bookingAt->addDays(30)->toDateString();
                $this->upsert('CustomerInvoice', [
                    'id' => $invoiceId, 'accountBookId' => $companyId, 'customerId' => $customers[$customerIndex]['id'],
                    'number' => $invoiceNumber, 'externalReference' => $bookingNumber, 'date' => $invoiceDate, 'dueDate' => $dueDate,
                    'currency' => 'MYR', 'exchangeRate' => '1.00000000', 'subtotal' => $this->money($total), 'taxTotal' => '0.00',
                    'total' => $this->money($total), 'paid' => '0.00', 'balance' => $this->money($total), 'status' => 'ISSUED',
                    'notes' => 'DEMO SAMPLE invoice linked to travel booking '.$bookingNumber.'. Not a tax document.', 'einvoiceStatus' => 'NOT_SUBMITTED',
                    'einvoiceUuid' => null, 'einvoiceLongId' => null, 'einvoiceQR' => null, 'einvoiceValidatedAt' => null,
                    'createdAt' => $bookingAt, 'updatedAt' => $bookingAt,
                ]);
                $lineId = $this->demoUuid('customer-invoice-line:'.$invoiceSerial);
                $this->upsert('CustomerInvoiceLine', [
                    'id' => $lineId, 'invoiceId' => $invoiceId, 'itemId' => null,
                    'description' => '[DEMO] '.$package['name'].' · '.$departureDate->format('d M Y').' · '.$travelers.' traveler(s)',
                    'classification' => 'TRAVEL_PACKAGE', 'quantity' => $travelers, 'unitPrice' => $this->money($unitPrice - $discount),
                    'discount' => '0.00', 'taxCodeId' => null, 'taxAmount' => '0.00', 'subtotal' => $this->money($total), 'total' => $this->money($total), 'lineNo' => 1,
                ]);
                $journalId = $this->postJournal($companyId, $fiscalYearId, $invoiceDate, $this->journalNumber('CI', $invoiceSerial),
                    'Demo travel package invoice '.$invoiceNumber, $invoiceNumber, [
                        [$accounts['1200'], $total, 0, 'Demo accounts receivable'], [$accounts['4000'], 0, $total, 'Demo travel sales revenue'],
                    ], $bookingAt);
                $amountPaid = $slot === 0 ? round($total * .4, 2) : $total;
                $receiptSerial++;
                $paymentNumber = 'DEMO26-RC-'.str_pad((string) $receiptSerial, 4, '0', STR_PAD_LEFT);
                $paymentId = $this->demoUuid('customer-payment:'.$receiptSerial);
                $paymentAt = $bookingAt->addDays(2);
                $paymentMethod = $slot === 0 ? 'EFT' : 'BANK';
                $paymentJournalId = $this->postJournal($companyId, $fiscalYearId, $paymentAt->toDateString(), $this->journalNumber('RC', $receiptSerial),
                    'Demo customer receipt '.$paymentNumber, $paymentNumber, [
                        [$accounts['1010'], $amountPaid, 0, 'Demo bank receipt'], [$accounts['1200'], 0, $amountPaid, 'Demo accounts receivable settled'],
                    ], $paymentAt);
                $this->upsert('CustomerPayment', [
                    'id' => $paymentId, 'accountBookId' => $companyId, 'number' => $paymentNumber, 'externalReference' => $bookingNumber.'-PAYMENT',
                    'customerId' => $customers[$customerIndex]['id'], 'date' => $paymentAt->toDateString(), 'amount' => $this->money($amountPaid),
                    'method' => $paymentMethod, 'reference' => 'DEMO26-REF-'.str_pad((string) $receiptSerial, 4, '0', STR_PAD_LEFT),
                    'notes' => 'DEMO SAMPLE customer payment for booking '.$bookingNumber, 'proofStorageKey' => null, 'proofFileName' => null,
                    'proofMimeType' => null, 'proofSizeBytes' => null, 'status' => 'POSTED', 'journalId' => $paymentJournalId,
                    'createdAt' => $paymentAt, 'updatedAt' => $paymentAt,
                ]);
                $applicationId = $this->demoUuid('customer-payment-application:'.$receiptSerial);
                $this->upsert('CustomerPaymentApplication', ['id' => $applicationId, 'paymentId' => $paymentId, 'invoiceId' => $invoiceId, 'amount' => $this->money($amountPaid), 'createdAt' => $paymentAt]);
                $balance = round($total - $amountPaid, 2);
                DB::table('CustomerInvoice')->where('id', $invoiceId)->update(['paid' => $this->money($amountPaid), 'balance' => $this->money($balance), 'status' => $balance <= 0 ? 'PAID' : 'PARTIAL', 'updatedAt' => $paymentAt]);
                $this->upsert('TravelBookingPayment', [
                    'id' => $this->demoUuid('travel-booking-payment:'.$bookingSerial), 'bookingId' => $bookingId,
                    'financePaymentId' => $paymentId, 'paymentNumber' => $paymentNumber, 'amount' => $this->money($amountPaid),
                    'date' => $paymentAt->toDateString(), 'method' => $paymentMethod, 'reference' => $bookingNumber,
                    'proofStorageKey' => null, 'proofFileName' => null, 'proofMimeType' => null, 'proofSizeBytes' => null, 'createdAt' => $paymentAt,
                ]);
                DB::table('TravelBooking')->where('id', $bookingId)->update(['financeInvoiceId' => $invoiceId, 'financeInvoiceNumber' => $invoiceNumber, 'updatedAt' => $paymentAt]);
            }

            $this->seedSupplierDocuments($companyId, $userId, $fiscalYearId, $suppliers, $accounts, $banks, $month, $monthDate);
            $this->seedMonthlyCashTransactions($companyId, $userId, $fiscalYearId, $accounts, $banks['cash']->id, $month, $monthDate);

            if ($month % 2 === 0) {
                $this->seedTransfer($companyId, $userId, $fiscalYearId, $accounts, $banks, $month, $monthDate);
            }
        }
    }

    /** @param list<array{id: string, name: string, service: string}> $suppliers @param array<string, string> $accounts @param array{cash: object, primary: object, secondary: object} $banks */
    private function seedSupplierDocuments(string $companyId, string $userId, string $fiscalYearId, array $suppliers, array $accounts, array $banks, int $month, CarbonImmutable $monthDate): void
    {
        for ($slot = 0; $slot < 2; $slot++) {
            $serial = (($month - 1) * 2) + $slot + 1;
            $supplier = $suppliers[($month + $slot - 1) % count($suppliers)];
            $amount = 920 + (($month * 257 + $slot * 389) % 1780);
            $amount = round($amount, 2);
            $date = $monthDate->setDay($slot === 0 ? 8 : 19)->setTime(14, 0);
            $invoiceId = $this->demoUuid('supplier-invoice:'.$serial);
            $number = 'DEMO26-SI-'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
            $this->upsert('SupplierInvoice', [
                'id' => $invoiceId, 'accountBookId' => $companyId, 'supplierId' => $supplier['id'], 'number' => $number,
                'date' => $date->toDateString(), 'dueDate' => $date->addDays(30)->toDateString(), 'currency' => 'MYR',
                'subtotal' => $this->money($amount), 'taxTotal' => '0.00', 'total' => $this->money($amount), 'paid' => '0.00',
                'balance' => $this->money($amount), 'status' => 'ISSUED',
                'notes' => 'DEMO SAMPLE supplier bill for '.$supplier['service'].'. Not an actual payable.', 'createdAt' => $date, 'updatedAt' => $date,
            ]);
            $this->upsert('SupplierInvoiceLine', [
                'id' => $this->demoUuid('supplier-invoice-line:'.$serial), 'invoiceId' => $invoiceId, 'itemId' => null,
                'description' => '[DEMO] '.$supplier['service'].' · '.$date->format('F Y'), 'quantity' => 1, 'unitPrice' => $this->money($amount),
                'discount' => '0.00', 'taxCodeId' => null, 'taxAmount' => '0.00', 'subtotal' => $this->money($amount), 'total' => $this->money($amount), 'lineNo' => 1,
            ]);
            $journalNo = $this->journalNumber('SI', $serial);
            $this->postJournal($companyId, $fiscalYearId, $date->toDateString(), $journalNo, 'Demo supplier bill '.$number, $number,
                [[$accounts['5000'], $amount, 0, 'Demo travel cost of sales'], [$accounts['2000'], 0, $amount, 'Demo accounts payable']], $date);

            $payAmount = $slot === 0 ? $amount : round($amount * .65, 2);
            // Keep every seeded document within its invoice month (and within Oct 2026).
            $paymentDate = $date->addDays($slot === 0 ? 10 : 1);
            $paymentNo = 'DEMO26-SP-'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
            $paymentId = $this->demoUuid('supplier-payment:'.$serial);
            $paymentJournalNo = $this->journalNumber('SP', $serial);
            $this->postJournal($companyId, $fiscalYearId, $paymentDate->toDateString(), $paymentJournalNo, 'Demo supplier payment '.$paymentNo, $paymentNo,
                [[$accounts['2000'], $payAmount, 0, 'Demo accounts payable settled'], [$accounts['1020'], 0, $payAmount, 'Demo bank payment']], $paymentDate);
            $this->upsert('SupplierPayment', [
                'id' => $paymentId, 'accountBookId' => $companyId, 'number' => $paymentNo, 'supplierId' => $supplier['id'],
                'date' => $paymentDate->toDateString(), 'amount' => $this->money($payAmount), 'method' => 'BANK',
                'reference' => 'DEMO26-BANK-'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT),
                'notes' => 'DEMO SAMPLE supplier settlement for '.$number, 'status' => 'POSTED', 'journalId' => $this->demoUuid('journal:'.$paymentJournalNo),
                'createdAt' => $paymentDate, 'updatedAt' => $paymentDate,
            ]);
            $this->upsert('SupplierPaymentApplication', [
                'id' => $this->demoUuid('supplier-payment-application:'.$serial), 'paymentId' => $paymentId,
                'invoiceId' => $invoiceId, 'amount' => $this->money($payAmount), 'createdAt' => $paymentDate,
            ]);
            $balance = round($amount - $payAmount, 2);
            DB::table('SupplierInvoice')->where('id', $invoiceId)->update(['paid' => $this->money($payAmount), 'balance' => $this->money($balance), 'status' => $balance <= 0 ? 'PAID' : 'PARTIAL', 'updatedAt' => $paymentDate]);
        }
    }

    /** @param array<string, string> $accounts */
    private function seedMonthlyCashTransactions(string $companyId, string $userId, string $fiscalYearId, array $accounts, string $cashBankId, int $month, CarbonImmutable $monthDate): void
    {
        $date = $monthDate->setDay($month === 10 ? 20 : 24)->setTime(15, 0);
        $receiptAmount = 90 + $month * 13;
        $paymentAmount = 45 + $month * 9;
        foreach ([
            ['kind' => 'RECEIPT', 'serial' => $month, 'amount' => $receiptAmount, 'account' => '4000', 'description' => 'DEMO SAMPLE walk-in map and guide sales'],
            ['kind' => 'PAYMENT', 'serial' => $month, 'amount' => $paymentAmount, 'account' => '5100', 'description' => 'DEMO SAMPLE postage and office supplies'],
        ] as $index => $transaction) {
            $number = 'DEMO26-'.($transaction['kind'] === 'RECEIPT' ? 'CR' : 'CP').'-'.str_pad((string) $transaction['serial'], 4, '0', STR_PAD_LEFT);
            $journalNo = $this->journalNumber($transaction['kind'] === 'RECEIPT' ? 'CR' : 'CP', $month);
            $cashLine = $transaction['kind'] === 'RECEIPT'
                ? [[$accounts['1000'], $transaction['amount'], 0, $transaction['description']], [$accounts[$transaction['account']], 0, $transaction['amount'], $transaction['description']]]
                : [[$accounts[$transaction['account']], $transaction['amount'], 0, $transaction['description']], [$accounts['1000'], 0, $transaction['amount'], $transaction['description']]];
            $journalId = $this->postJournal($companyId, $fiscalYearId, $date->toDateString(), $journalNo, ucfirst(strtolower($transaction['kind'])).' '.$number, $number, $cashLine, $date);
            $this->upsert('AtlasCashTransaction', [
                'id' => $this->demoUuid('cash-transaction:'.$number), 'accountBookId' => $companyId, 'kind' => $transaction['kind'],
                'number' => $number, 'cashBankAccountId' => $cashBankId, 'counterpartAccountId' => $accounts[$transaction['account']],
                'journalEntryId' => $journalId, 'date' => $date->toDateString(), 'amount' => $this->money($transaction['amount']),
                'method' => 'CASH', 'description' => $transaction['description'], 'reference' => $number, 'status' => 'POSTED',
                'createdById' => $userId, 'createdAt' => $date, 'updatedAt' => $date,
            ]);
        }
    }

    /** @param array<string, string> $accounts @param array{cash: object, primary: object, secondary: object} $banks */
    private function seedTransfer(string $companyId, string $userId, string $fiscalYearId, array $accounts, array $banks, int $month, CarbonImmutable $monthDate): void
    {
        $serial = intdiv($month, 2);
        $number = 'DEMO26-TF-'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
        $amount = 500 + ($month * 175);
        $date = $monthDate->setDay($month === 10 ? 20 : 25)->setTime(11, 0);
        $journalNo = $this->journalNumber('TF', $serial);
        $journalId = $this->postJournal($companyId, $fiscalYearId, $date->toDateString(), $journalNo, 'Demo interbank transfer '.$number, $number,
            [[$accounts['1020'], $amount, 0, 'Demo transfer to secondary bank'], [$accounts['1010'], 0, $amount, 'Demo transfer from primary bank']], $date);
        $this->upsert('AtlasFundTransfer', [
            'id' => $this->demoUuid('fund-transfer:'.$number), 'accountBookId' => $companyId, 'number' => $number,
            'sourceBankAccountId' => $banks['primary']->id, 'destinationBankAccountId' => $banks['secondary']->id,
            'journalEntryId' => $journalId, 'date' => $date->toDateString(), 'amount' => $this->money($amount),
            'description' => 'DEMO SAMPLE monthly liquidity transfer', 'reference' => $number, 'status' => 'POSTED',
            'createdById' => $userId, 'createdAt' => $date, 'updatedAt' => $date,
        ]);
    }

    /** @param array{cash: object, primary: object, secondary: object} $banks @param array<string, string> $accounts */
    private function seedBankReconciliations(string $companyId, string $userId, array $banks, array $accounts, CarbonImmutable $now): void
    {
        foreach (['primary', 'secondary'] as $bankKey) {
            $bank = $banks[$bankKey];
            $accountId = $accounts[$bank->glAccountCode];
            $runningBalance = (float) $bank->openingBalance;
            for ($month = 1; $month <= 10; $month++) {
                $start = CarbonImmutable::create(self::YEAR, $month, 1, 0, 0, 0, 'Asia/Kuala_Lumpur')->toDateString();
                $end = CarbonImmutable::create(self::YEAR, $month, 1, 0, 0, 0, 'Asia/Kuala_Lumpur')
                    ->setDay($month === 10 ? 20 : CarbonImmutable::create(self::YEAR, $month, 1)->endOfMonth()->day)->toDateString();
                $lines = DB::table('JournalLine as line')->join('JournalEntry as journal', 'journal.id', '=', 'line.journalId')
                    ->where('journal.accountBookId', $companyId)->where('journal.status', 'POSTED')->where('line.accountId', $accountId)
                    ->whereBetween('journal.date', [$start, $end])->orderBy('journal.date')->orderBy('journal.number')
                    ->get(['line.id', 'line.debit', 'line.credit', 'line.description', 'journal.date', 'journal.number']);
                if ($lines->isEmpty()) {
                    continue;
                }

                $monthEndBalance = $runningBalance;
                foreach ($lines as $line) {
                    $monthEndBalance += (float) $line->debit - (float) $line->credit;
                }
                $statementDate = CarbonImmutable::create(self::YEAR, $month, 1, 0, 0, 0, 'Asia/Kuala_Lumpur')
                    ->setDay($month === 10 ? 20 : CarbonImmutable::create(self::YEAR, $month, 1)->endOfMonth()->day);
                $reconciliationId = $this->demoUuid('bank-reconciliation:'.$bankKey.':'.$month);
                $this->upsert('BankReconciliation', [
                    'id' => $reconciliationId, 'accountBookId' => $companyId, 'bankAccountId' => $bank->id,
                    'statementDate' => $statementDate->toDateString(), 'statementBalance' => $this->money($monthEndBalance),
                    'status' => 'COMPLETED', 'createdById' => $userId, 'createdAt' => $statementDate, 'updatedAt' => $statementDate,
                ]);
                foreach ($lines as $index => $line) {
                    $signedAmount = (float) $line->debit - (float) $line->credit;
                    $this->upsert('BankStatementLine', [
                        'id' => $this->demoUuid('bank-statement-line:'.$bankKey.':'.$month.':'.$index),
                        'reconciliationId' => $reconciliationId, 'transactionDate' => $line->date,
                        'description' => '[DEMO] '.($line->description ?: $line->number), 'reference' => $line->number,
                        'amount' => $this->money($signedAmount), 'matchedJournalLineId' => $line->id,
                        'matchedAt' => $statementDate, 'createdAt' => $statementDate,
                    ]);
                }
                $runningBalance = $monthEndBalance;
            }
        }
    }

    /** @param array<string, string> $accounts */
    private function postJournal(string $companyId, string $fiscalYearId, string $date, string $number, string $description, string $reference, array $lines, CarbonImmutable $createdAt): string
    {
        $debit = round(array_sum(array_column($lines, 1)), 2);
        $credit = round(array_sum(array_column($lines, 2)), 2);
        if (abs($debit - $credit) > 0.01) {
            throw new \LogicException('Demo journal entry '.$number.' is not balanced.');
        }
        $journalId = $this->demoUuid('journal:'.$number);
        $this->upsert('JournalEntry', [
            'id' => $journalId, 'accountBookId' => $companyId, 'number' => $number, 'fiscalYearId' => $fiscalYearId,
            'date' => $date, 'description' => '[DEMO] '.$description, 'reference' => $reference, 'status' => 'POSTED',
            'totalDebit' => $this->money($debit), 'totalCredit' => $this->money($credit), 'createdAt' => $createdAt, 'updatedAt' => $createdAt,
        ]);
        foreach ($lines as $index => [$accountId, $lineDebit, $lineCredit, $lineDescription]) {
            $this->upsert('JournalLine', [
                'id' => $this->demoUuid('journal-line:'.$number.':'.$index), 'journalId' => $journalId, 'accountId' => $accountId,
                'description' => '[DEMO] '.$lineDescription, 'debit' => $this->money($lineDebit), 'credit' => $this->money($lineCredit),
            ]);
        }

        return $journalId;
    }

    /** @param array<string, mixed> $row */
    private function upsert(string $table, array $row): void
    {
        DB::table($table)->upsert([$row], ['id'], array_values(array_diff(array_keys($row), ['id', 'createdAt'])));
    }

    private function journalNumber(string $sourceType, int $serial): string
    {
        return 'DEMO26-JV-'.$sourceType.'-'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
    }

    private function demoUuid(string $key): string
    {
        $hex = substr(hash('sha256', 'atlas-travel-finance-demo:'.$key), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    private function money(float|int $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
