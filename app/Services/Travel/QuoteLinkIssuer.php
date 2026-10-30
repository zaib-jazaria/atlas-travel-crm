<?php

namespace App\Services\Travel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class QuoteLinkIssuer
{
    /** @return array{url: string, token: string, phone: ?string, email: ?string, reference: string, customer: string} */
    public function issue(string $companyId, string $role, string $userId, string $bookingId, ?array $contact = null): array
    {
        abort_if($role === 'VIEWER', 403);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $details = DB::transaction(function () use ($companyId, $role, $userId, $bookingId, $token, $contact): array {
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $bookingId)
                ->when($role === 'CLERK', fn ($query) => $query->where('salesUserId', $userId))
                ->lockForUpdate()->first();
            abort_unless($booking, 404);
            if ($booking->status !== 'QUOTED') {
                throw ValidationException::withMessages(['booking' => 'Only an open quotation can be sent for acceptance.']);
            }
            $latestQuote = DB::table('TravelQuoteRevision')->where('bookingId', $bookingId)->orderByDesc('version')->first(['status']);
            if ($latestQuote?->status === 'ACCEPTED') {
                throw ValidationException::withMessages(['booking' => 'The customer has already accepted this quotation. Confirm the booking instead.']);
            }
            $customer = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $booking->customerId)->first();
            $package = DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $booking->packageId)->first();
            $departure = $booking->departureId ? DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('id', $booking->departureId)->first() : null;
            abort_unless($customer && $package, 404);
            if ($contact !== null) {
                $contactUpdate = ['updatedAt' => now()];
                if (array_key_exists('customerEmail', $contact)) {
                    $customer->email = $contact['customerEmail'];
                    $contactUpdate['email'] = $customer->email;
                }
                if (array_key_exists('customerPhone', $contact)) {
                    $customer->phone = $contact['customerPhone'];
                    $contactUpdate['phone'] = $customer->phone;
                }
                DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $customer->id)->update($contactUpdate);
            }
            $company = $this->companyDetails($companyId);
            $latest = DB::table('TravelQuoteRevision')->where('bookingId', $bookingId)->max('version') ?? 0;
            $legacyUnitPrice = round((float) $booking->listUnitPrice - (float) $booking->discountPerTraveler, 2);
            $passengerTypes = [
                ['type' => 'Adult', 'count' => (int) ($booking->adults ?? $booking->travelers), 'unitPrice' => (float) ($booking->adultUnitPrice ?? $legacyUnitPrice)],
                ['type' => 'Child with Bed', 'count' => (int) ($booking->childrenWithBed ?? $booking->children ?? 0), 'unitPrice' => (float) ($booking->childWithBedUnitPrice ?? $legacyUnitPrice)],
                ['type' => 'Child without bed', 'count' => (int) ($booking->childrenWithoutBed ?? 0), 'unitPrice' => (float) ($booking->childWithoutBedUnitPrice ?? $legacyUnitPrice)],
                ['type' => 'Infant', 'count' => (int) ($booking->infants ?? 0), 'unitPrice' => (float) ($booking->infantUnitPrice ?? $legacyUnitPrice)],
                ['type' => 'Single', 'count' => (int) ($booking->single ?? 0), 'unitPrice' => (float) ($booking->singleUnitPrice ?? $legacyUnitPrice)],
            ];
            DB::table('TravelQuoteRevision')->where('bookingId', $bookingId)->whereIn('status', ['SENT', 'LINK_READY'])->update(['status' => 'SUPERSEDED']);
            DB::table('TravelQuoteRevision')->insert([
                'id' => (string) Str::uuid(), 'bookingId' => $bookingId, 'version' => $latest + 1,
                'tokenHash' => hash('sha256', $token), 'status' => 'LINK_READY',
                'snapshot' => json_encode([
                    'reference' => $booking->reference, 'customerName' => $customer->name,
                    'customerEmail' => $customer->email, 'customerPhone' => $customer->phone,
                    'packageName' => $package->name, 'destination' => $package->destination,
                    'departureDate' => $departure?->departureDate ?? $booking->requestedDepartureDate,
                    'travelers' => $booking->travelers,
                    'adults' => $booking->adults ?? $booking->travelers,
                    'children' => $booking->children ?? 0,
                    'childrenWithBed' => $booking->childrenWithBed ?? $booking->children ?? 0,
                    'childrenWithoutBed' => $booking->childrenWithoutBed ?? 0,
                    'infants' => $booking->infants ?? 0,
                    'single' => $booking->single ?? 0,
                    'passengerTypes' => $passengerTypes,
                    'unitPrice' => $legacyUnitPrice,
                    'extras' => is_string($booking->extraItems) ? json_decode($booking->extraItems, true) : $booking->extraItems,
                    'total' => (float) $booking->total, 'currency' => 'MYR',
                    'specialRequirements' => $package->specialRequirements,
                    'issuedAt' => now()->toIso8601String(), 'company' => $company,
                ], JSON_THROW_ON_ERROR),
                'expiresAt' => now()->addDays(7), 'createdById' => $userId, 'createdAt' => now(),
            ]);

            return ['reference' => $booking->reference, 'customer' => $customer->name, 'phone' => $customer->phone, 'email' => $customer->email];
        });

        return [
            ...$details,
            'token' => $token,
            'url' => rtrim((string) config('atlas.public_url'), '/').route('quotes.public', ['token' => $token], false),
        ];
    }

    /** @return array<string, mixed> */
    private function companyDetails(string $companyId): array
    {
        $company = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first();
        $logo = $company?->logoData && in_array($company->logoMimeType, ['image/png', 'image/jpeg', 'image/webp'], true)
            ? 'data:'.$company->logoMimeType.';base64,'.$company->logoData
            : null;
        $address = array_values(array_unique(array_filter(array_map(
            fn (?string $line): string => trim((string) $line, " \t\n\r\0\x0B,"),
            [
                $company?->legalAddress1 ?: $company?->mailingAddress1,
                $company?->legalAddress2 ?: $company?->mailingAddress2,
                $company?->legalPostCode ?: $company?->mailingPostCode,
                $company?->legalCity ?: $company?->mailingCity,
                $company?->legalState ?: $company?->mailingState,
                $company?->legalCountry ?: $company?->mailingCountry,
            ],
        )), SORT_FLAG_CASE | SORT_STRING));

        return [
            'name' => $company?->name ?? DB::table('AccountBook')->where('id', $companyId)->value('name') ?? 'Travel company',
            'registrationNumber' => $company?->registrationNumber,
            'tourismRegistrationNo' => $company?->tourismRegistrationNo,
            'tin' => $company?->tin,
            'sstRegistrationNo' => $company?->sstRegistrationNo,
            'phone' => $company?->phonePrimary,
            'email' => $company?->email,
            'website' => $company?->website,
            'address' => $address,
            'logo' => $logo,
        ];
    }
}
