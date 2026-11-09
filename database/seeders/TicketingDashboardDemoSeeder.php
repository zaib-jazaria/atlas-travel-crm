<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Adds fictional dashboard activity for Zaib without sending email or posting Finance entries. */
final class TicketingDashboardDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! in_array(strtolower(app()->environment()), ['local', 'development', 'testing'], true)) {
            throw new RuntimeException('Ticketing dashboard demo data is only available locally or in tests.');
        }
        $user = DB::table('User')->whereIn('accountBookId', DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->select('id'))->whereRaw('LOWER(email) = ?', ['zaib@jazaria.ai'])->where('active', true)->first();
        if (! $user || ! DB::table('AccountBook')->where('id', $user->accountBookId)->where('active', true)->exists()) {
            throw new RuntimeException('An active zaib@jazaria.ai account and company are required.');
        }
        DB::transaction(function () use ($user): void {
            $now = CarbonImmutable::now('Asia/Kuala_Lumpur');
            $companyId = $user->accountBookId;
            $note = 'Fictional dashboard demonstration data for zaib@jazaria.ai. No email sent or Finance transaction posted.';
            $names = ['Amina Rahman', 'Daniel Lim', 'Sara Khan', 'Hafiz Ismail', 'Mei Tan', 'Nadia Hassan'];
            $packages = [
                ['code' => 'TYO', 'name' => 'Tokyo Discovery', 'destination' => 'Tokyo, Japan', 'price' => 4200],
                ['code' => 'BALI', 'name' => 'Bali Escape', 'destination' => 'Bali, Indonesia', 'price' => 2800],
                ['code' => 'IST', 'name' => 'Istanbul Highlights', 'destination' => 'Istanbul, Turkiye', 'price' => 3600],
            ];
            foreach ($packages as $index => $package) {
                $packageId = $this->id($user->id, 'package-'.$index);
                DB::table('TravelPackage')->insertOrIgnore([
                    'id' => $packageId, 'accountBookId' => $companyId, 'code' => 'DEMO-ZAIB-'.$package['code'],
                    'name' => '[DEMO] '.$package['name'], 'destination' => $package['destination'], 'durationDays' => 5, 'durationNights' => 4,
                    'currency' => 'MYR', 'listPrice' => $package['price'], 'childWithBedListPrice' => $package['price'],
                    'childWithoutBedListPrice' => $package['price'], 'infantListPrice' => 500, 'singleListPrice' => $package['price'],
                    'defaultMinPax' => 1, 'defaultMaxPax' => 30, 'commissionType' => 'PERCENT', 'commissionValue' => 0,
                    'commissionUnit' => 'PER_BOOKING', 'active' => true, 'specialRequirements' => $note,
                    'created_by_id' => $user->id, 'created_at' => $now->toDateString(), 'createdAt' => $now->utc(), 'updatedAt' => $now->utc(),
                ]);
                DB::table('TravelDeparture')->insertOrIgnore([
                    'id' => $this->id($user->id, 'departure-'.$index), 'accountBookId' => $companyId, 'packageId' => $packageId,
                    'departureDate' => $now->addDays(35 + $index * 7)->toDateString(), 'returnDate' => $now->addDays(39 + $index * 7)->toDateString(),
                    'minimumPax' => 1, 'maximumPax' => 30, 'status' => 'OPEN', 'instructions' => $note,
                    'created_by_id' => $user->id, 'created_at' => $now->toDateString(), 'createdAt' => $now->utc(), 'updatedAt' => $now->utc(),
                ]);
            }
            foreach ($names as $index => $name) {
                DB::table('TravelCustomer')->insertOrIgnore([
                    'id' => $this->id($user->id, 'customer-'.$index), 'accountBookId' => $companyId, 'name' => '[DEMO] '.$name,
                    'email' => 'zaib-demo-'.($index + 1).'@example.test', 'phone' => null, 'notes' => $note,
                    'createdAt' => $now->utc(), 'updatedAt' => $now->utc(),
                ]);
            }
            $statuses = ['NEW', 'NEW', 'NEW', 'NEW', 'WON', 'WON', 'WON', 'LOST', 'LOST', 'CONTACTED', 'QUOTED', 'QUOTED', 'QUOTED'];
            foreach ($statuses as $index => $status) {
                $created = $now->subHours($index < 4 ? [2, 8, 20, 36][$index] : $index + 1);
                DB::table('TravelEnquiry')->insertOrIgnore([
                    'id' => $this->id($user->id, 'enquiry-'.$index), 'accountBookId' => $companyId,
                    'reference' => 'DEMO-ZAIB-EN-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                    'customerName' => '[DEMO] '.$names[$index % count($names)], 'email' => 'zaib-demo-'.($index % count($names) + 1).'@example.test',
                    'source' => 'Dashboard demo', 'requestedDestination' => $packages[$index % 3]['destination'],
                    'requestedTravelDate' => $now->addDays(35 + ($index % 3) * 7)->toDateString(), 'travelers' => 2,
                    'notes' => $note, 'followUpAt' => $now->addDay()->setTime(9, 0)->utc(), 'status' => $status,
                    'assignedToUserId' => $user->id, 'created_by_id' => $user->id, 'created_at' => $created->toDateString(),
                    'createdAt' => $created->utc(), 'updatedAt' => $created->utc(),
                ]);
            }
            $months = [
                ['CONFIRMED', 'CANCELLED'], ['CONFIRMED', 'CONFIRMED', 'QUOTED'], ['CONFIRMED', 'QUOTED'],
                ['CONFIRMED', 'CONFIRMED', 'CANCELLED'], ['CONFIRMED', 'CONFIRMED', 'QUOTED'],
                ['CONFIRMED', 'CONFIRMED', 'QUOTED', 'QUOTED', 'QUOTED'],
            ];
            foreach ($months as $monthIndex => $bookingStatuses) {
                $month = $now->startOfMonth()->subMonths(5 - $monthIndex);
                foreach ($bookingStatuses as $index => $status) {
                    $created = $monthIndex === 5 ? $now->subHours(5 + $index) : $month->addDays(10 + $index)->setTime(10, 0);
                    $packageIndex = $index % 3;
                    $package = $packages[$packageIndex];
                    $customerIndex = ($monthIndex + $index) % count($names);
                    $bookingId = $this->id($user->id, 'booking-'.$month->format('Y-m').'-'.$index);
                    $travelers = $index % 3 + 1;
                    $reference = 'DEMO-ZAIB-AT-'.$month->format('Ym').'-'.($index + 1);
                    DB::table('TravelBooking')->insertOrIgnore([
                        'id' => $bookingId, 'accountBookId' => $companyId, 'reference' => $reference,
                        'customerId' => $this->id($user->id, 'customer-'.$customerIndex), 'packageId' => $this->id($user->id, 'package-'.$packageIndex),
                        'departureId' => $this->id($user->id, 'departure-'.$packageIndex),
                        'requestedDepartureDate' => $now->addDays(35 + $packageIndex * 7)->toDateString(),
                        'enquiryId' => $monthIndex === 5 && $index >= 2 ? $this->id($user->id, 'enquiry-'.(8 + $index)) : null,
                        'salesUserId' => $user->id, 'status' => $status, 'travelers' => $travelers, 'adults' => $travelers,
                        'children' => 0, 'childrenWithBed' => 0, 'childrenWithoutBed' => 0, 'infants' => 0, 'single' => 0,
                        'adultUnitPrice' => $package['price'], 'childWithBedUnitPrice' => $package['price'], 'childWithoutBedUnitPrice' => $package['price'],
                        'infantUnitPrice' => 500, 'singleUnitPrice' => $package['price'], 'listUnitPrice' => $package['price'],
                        'discountPerTraveler' => 0, 'extraItems' => '[]', 'total' => $package['price'] * $travelers,
                        'commissionType' => 'PERCENT', 'commissionValue' => 0, 'commissionUnit' => 'PER_BOOKING', 'commissionAmount' => 0,
                        'commissionStatus' => 'PENDING', 'created_by_id' => $user->id, 'created_at' => $created->toDateString(),
                        'createdAt' => $created->utc(), 'updatedAt' => $created->utc(),
                    ]);
                    $quoteStatus = match ($status) {
                        'CONFIRMED' => 'ACCEPTED', 'CANCELLED' => 'DECLINED', default => $monthIndex === 5 ? 'SENT' : 'DECLINED',
                    };
                    DB::table('TravelQuoteRevision')->insertOrIgnore([
                        'id' => $this->id($user->id, 'quote-'.$month->format('Y-m').'-'.$index), 'bookingId' => $bookingId, 'version' => 1,
                        'tokenHash' => hash('sha256', random_bytes(32)), 'status' => $quoteStatus,
                        'snapshot' => json_encode(['reference' => $reference, 'customerName' => '[DEMO] '.$names[$customerIndex],
                            'customerEmail' => 'zaib-demo-'.($customerIndex + 1).'@example.test', 'customerPhone' => null,
                            'packageName' => '[DEMO] '.$package['name'], 'destination' => $package['destination'],
                            'departureDate' => $now->addDays(35 + $packageIndex * 7)->toDateString(), 'travelers' => $travelers,
                            'adults' => $travelers, 'children' => 0, 'infants' => 0, 'unitPrice' => $package['price'],
                            'extras' => [], 'total' => $package['price'] * $travelers, 'currency' => 'MYR', 'specialRequirements' => $note,
                            'issuedAt' => $created->toIso8601String(), 'company' => ['name' => '[DEMO] Travel workspace']], JSON_THROW_ON_ERROR),
                        'expiresAt' => $monthIndex === 5 ? $now->addDays(7)->utc() : $created->addDays(7)->utc(),
                        'respondedAt' => $quoteStatus === 'SENT' ? null : $created->addHour()->utc(),
                        'respondent' => $quoteStatus === 'SENT' ? null : '[DEMO] '.$names[$customerIndex],
                        'createdById' => $user->id, 'createdAt' => $created->utc(),
                    ]);
                }
            }
        });
        $this->command?->info('Added demo enquiries and six months of demo bookings for zaib@jazaria.ai. No emails or Finance postings were made.');
    }

    private function id(string $userId, string $key): string
    {
        $hash = hash('sha256', 'ticketing-dashboard-demo:'.$userId.':'.$key);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-a'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
    }
}
