<?php

namespace App\Services\Travel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BookingQuotationService
{
    /** @return array<string, mixed> */
    public function validate(array $input, bool $requireCustomerPhone = false): array
    {
        // Keep accepting legacy assistant/API payloads that only send `travelers`.
        $input['adults'] ??= $input['travelers'] ?? 1;
        $input['childrenWithBed'] ??= $input['children'] ?? 0;
        $input['childrenWithoutBed'] ??= 0;
        $input['single'] ??= 0;
        $input['children'] = (int) $input['childrenWithBed'] + (int) $input['childrenWithoutBed'];
        $input['infants'] ??= 0;
        if (array_key_exists('sellUnitPrice', $input)) {
            foreach (['childWithBedUnitPrice', 'childWithoutBedUnitPrice', 'infantUnitPrice', 'singleUnitPrice'] as $legacyPriceField) {
                $input[$legacyPriceField] ??= $input['sellUnitPrice'];
            }
        }
        foreach ($input['extraItems'] ?? [] as $index => $item) {
            $type = strtoupper((string) ($item['type'] ?? ''));
            if (in_array($type, ['TIPPING', 'VISA', 'CUSTOMS'], true)) {
                $details = trim((string) ($item['details'] ?? ''));
                $input['extraItems'][$index]['name'] = match ($type) {
                    'CUSTOMS' => 'Customs'.($details !== '' ? ': '.$details : ''),
                    'VISA' => 'Visa',
                    default => 'Tipping',
                };
            }
        }
        $input['adultUnitPrice'] ??= $input['sellUnitPrice'] ?? null;
        $data = validator($input, [
            'customerName' => ['required', 'string', 'min:2', 'max:160'], 'customerEmail' => ['nullable', 'email', 'max:255'],
            'customerPhone' => [$requireCustomerPhone ? 'required' : 'nullable', 'string', 'max:40',
                function (string $attribute, mixed $value, \Closure $fail) use ($requireCustomerPhone): void {
                    if ($requireCustomerPhone && strlen(preg_replace('/\D/', '', (string) $value)) < 10) {
                        $fail('Enter a complete customer phone number after the country code.');
                    }
                }], 'packageId' => ['required', 'uuid'],
            'departureId' => ['nullable', 'uuid'], 'departureDate' => ['nullable', 'date_format:Y-m-d'], 'enquiryId' => ['nullable', 'uuid'],
            'adults' => ['required', 'integer', 'between:0,50'], 'childrenWithBed' => ['required', 'integer', 'between:0,50'],
            'childrenWithoutBed' => ['required', 'integer', 'between:0,50'], 'single' => ['required', 'integer', 'between:0,50'],
            'children' => ['required', 'integer', 'between:0,100'], 'infants' => ['required', 'integer', 'between:0,50'],
            'sellUnitPrice' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'adultUnitPrice' => ['nullable', 'numeric', 'between:0,10000000', 'decimal:0,2'],
            'childWithBedUnitPrice' => ['nullable', 'numeric', 'between:0,10000000', 'decimal:0,2'],
            'childWithoutBedUnitPrice' => ['nullable', 'numeric', 'between:0,10000000', 'decimal:0,2'],
            'infantUnitPrice' => ['nullable', 'numeric', 'between:0,10000000', 'decimal:0,2'],
            'singleUnitPrice' => ['nullable', 'numeric', 'between:0,10000000', 'decimal:0,2'],
            'extraItems' => ['array', 'max:30'], 'extraItems.*.name' => ['required', 'string', 'min:1', 'max:120'],
            'extraItems.*.type' => ['nullable', 'in:TIPPING,VISA,CUSTOMS'],
            'extraItems.*.details' => ['nullable', 'string', 'max:120', 'required_if:extraItems.*.type,CUSTOMS'],
            'extraItems.*.quantity' => ['required', 'numeric', 'between:0.01,10000'],
            'extraItems.*.unitPrice' => ['required', 'numeric', 'between:0,10000000'], 'extraItems.*.perTraveler' => ['required', 'boolean'],
        ])->validate();

        $data['travelers'] = (int) $data['adults'] + (int) $data['childrenWithBed'] + (int) $data['childrenWithoutBed']
            + (int) $data['infants'] + (int) $data['single'];
        if ($data['travelers'] < 1 || $data['travelers'] > 50) {
            throw ValidationException::withMessages(['adults' => 'Enter at least one traveller and no more than 50 travellers in total.']);
        }

        return [...$data, 'customerEmail' => trim($data['customerEmail'] ?? '') ?: null,
            'customerPhone' => trim($data['customerPhone'] ?? '') ?: null, 'departureId' => $data['departureId'] ?? null,
            'departureDate' => $data['departureDate'] ?? null, 'enquiryId' => $data['enquiryId'] ?? null];
    }

    public function create(string $companyId, string $userId, string $role, array $data): string
    {
        abort_if($role === 'VIEWER', 403);

        return DB::transaction(function () use ($companyId, $userId, $role, $data): string {
            return $this->save($companyId, $userId, $role, $data);
        }, 3);
    }

    public function update(string $companyId, string $userId, string $role, string $id, array $data): void
    {
        abort_if($role === 'VIEWER', 403);
        DB::transaction(function () use ($companyId, $userId, $role, $id, $data): void {
            $booking = $this->booking($companyId, $userId, $role, $id, true);
            if ($booking->status !== 'QUOTED' || $booking->financeInvoiceId
                || DB::table('TravelBookingPayment')->where('bookingId', $id)->exists()) {
                throw ValidationException::withMessages(['booking' => 'Only quotations without an invoice or receipt can be edited.']);
            }
            $latestQuoteStatus = DB::table('TravelQuoteRevision')->where('bookingId', $id)->orderByDesc('version')->value('status');
            $editRequest = null;
            if ($latestQuoteStatus === 'ACCEPTED') {
                $editRequest = DB::table('AtlasBookingEditRequest')->where('accountBookId', $companyId)
                    ->where('bookingId', $id)->where('status', 'APPROVED')->where('requestedById', $userId)
                    ->lockForUpdate()->first();
                if (! $editRequest) {
                    throw ValidationException::withMessages(['booking' => 'A superior must approve your edit request before changing an accepted quotation.']);
                }
            }
            if ($data['travelers'] < DB::table('TravelPassenger')->where('bookingId', $id)->count()) {
                throw ValidationException::withMessages(['travelers' => 'Traveller count cannot be lower than passenger records already entered.']);
            }
            $this->save($companyId, $userId, $role, $data, $booking);
            DB::table('TravelQuoteRevision')->where('bookingId', $id)->whereIn('status', ['SENT', 'LINK_READY', 'ACCEPTED'])->update(['status' => 'SUPERSEDED']);
            if ($editRequest) {
                DB::table('AtlasBookingEditRequest')->where('id', $editRequest->id)->update(['status' => 'CONSUMED', 'consumedAt' => now(), 'updated_at' => now()]);
            }
        }, 3);
    }

    public function delete(string $companyId, string $userId, string $role, string $id): void
    {
        abort_if($role === 'VIEWER', 403);
        DB::transaction(function () use ($companyId, $userId, $role, $id): void {
            $booking = $this->booking($companyId, $userId, $role, $id, true);
            if ($booking->status !== 'QUOTED' || $booking->financeInvoiceId
                || DB::table('TravelBookingPayment')->where('bookingId', $id)->exists()
                || DB::table('TravelQuoteRevision')->where('bookingId', $id)->exists()) {
                throw ValidationException::withMessages(['booking' => 'This booking has confirmation, Finance or customer quote history. Keep it for audit.']);
            }
            DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)->delete();
        });
    }

    public function booking(string $companyId, string $userId, string $role, string $id, bool $lock = false): object
    {
        $query = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id);
        if ($role === 'CLERK') {
            $query->where('salesUserId', $userId);
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function save(string $companyId, string $userId, string $role, array $data, ?object $booking = null): string
    {
        $package = DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $data['packageId'])
            ->where('active', true)->when($role === 'CLERK', fn ($query) => $query->where('created_by_id', $userId))->lockForUpdate()->first();
        abort_unless($package, 404);
        if ($data['enquiryId']) {
            $enquiry = DB::table('TravelEnquiry')->where('accountBookId', $companyId)->where('id', $data['enquiryId'])
                ->when($role === 'CLERK', fn ($query) => $query->where('assignedToUserId', $userId))->first();
            abort_unless($enquiry, 404);
        }
        if ($data['departureId'] && $data['departureDate']) {
            throw ValidationException::withMessages(['departureId' => 'Choose a scheduled departure or a custom date, not both.']);
        }
        if ($data['departureId']) {
            $departure = DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('packageId', $package->id)
                ->where('id', $data['departureId'])->when($role === 'CLERK', fn ($query) => $query->where('created_by_id', $userId))->first();
            if (! $departure || in_array($departure->status, ['CANCELLED', 'COMPLETED', 'FULL'], true)) {
                throw ValidationException::withMessages(['departureId' => 'That departure is not open for bookings.']);
            }
            $reserved = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('departureId', $departure->id)
                ->where('status', 'CONFIRMED')->sum('travelers');
            if ($departure->maximumPax && $reserved + $data['travelers'] > $departure->maximumPax) {
                throw ValidationException::withMessages(['travelers' => 'This departure does not have enough remaining seats.']);
            }
        }
        $listCents = (int) round((float) $package->listPrice * 100);
        $packagePrices = [
            'adults' => (float) ($package->promoPrice ?? $package->listPrice),
            'childrenWithBed' => (float) ($package->childWithBedListPrice ?? $package->listPrice),
            'childrenWithoutBed' => (float) ($package->childWithoutBedListPrice ?? $package->listPrice),
            'infants' => (float) ($package->infantListPrice ?? $package->listPrice),
            'single' => (float) ($package->singleListPrice ?? $package->listPrice),
        ];
        $categoryListPrices = [
            'adults' => (float) $package->listPrice,
            'childrenWithBed' => (float) ($package->childWithBedListPrice ?? $package->listPrice),
            'childrenWithoutBed' => (float) ($package->childWithoutBedListPrice ?? $package->listPrice),
            'infants' => (float) ($package->infantListPrice ?? $package->listPrice),
            'single' => (float) ($package->singleListPrice ?? $package->listPrice),
        ];
        $defaultSellCents = (int) round((float) ($data['adultUnitPrice'] ?? $packagePrices['adults']) * 100);
        $categoryCounts = [
            'adults' => (int) $data['adults'],
            'childrenWithBed' => (int) $data['childrenWithBed'],
            'childrenWithoutBed' => (int) $data['childrenWithoutBed'],
            'infants' => (int) $data['infants'],
            'single' => (int) $data['single'],
        ];
        $priceFields = [
            'adults' => 'adultUnitPrice', 'childrenWithBed' => 'childWithBedUnitPrice',
            'childrenWithoutBed' => 'childWithoutBedUnitPrice', 'infants' => 'infantUnitPrice', 'single' => 'singleUnitPrice',
        ];
        $categoryPrices = [];
        $usesLegacyUniformPrice = ($data['sellUnitPrice'] ?? null) !== null;
        foreach ($priceFields as $category => $field) {
            $categoryPrices[$category] = (int) round((float) ($data[$field] ?? $packagePrices[$category]) * 100);
            $categoryLimitCents = $usesLegacyUniformPrice
                ? $listCents
                : (int) round($categoryListPrices[$category] * 100);
            if ($categoryPrices[$category] > $categoryLimitCents) {
                throw ValidationException::withMessages([$field => 'The passenger price cannot exceed the package list price for this category.']);
            }
        }
        $packageSalesCents = collect($categoryCounts)->sum(fn ($count, $category) => $count * $categoryPrices[$category]);
        $extras = collect($data['extraItems'] ?? [])->map(fn ($item) => [
            'type' => $item['type'] ?? null, 'details' => trim((string) ($item['details'] ?? '')) ?: null,
            'name' => trim($item['name']), 'quantity' => (float) $item['quantity'],
            'unitPrice' => (float) $item['unitPrice'], 'perTraveler' => (bool) $item['perTraveler'],
        ])->all();
        $extrasCents = collect($extras)->sum(fn ($item) => (int) round($item['quantity'] * $item['unitPrice'] * ($item['perTraveler'] ? $data['travelers'] : 1) * 100));
        $totalCents = $packageSalesCents + $extrasCents;
        $commissionFactor = $listCents > 0 ? $packageSalesCents / ($listCents * $data['travelers']) : 0;
        $base = $package->commissionUnit === 'PER_TRAVELER' ? (float) $package->commissionValue * $data['travelers'] : (float) $package->commissionValue;
        $commission = $package->commissionType === 'PERCENT'
            ? round($packageSalesCents * (float) $package->commissionValue / 10000, 2)
            : round($base * $commissionFactor, 2);
        $customer = $booking ? DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $booking->customerId)->first() : null;
        $email = $data['customerEmail'] ? strtolower(trim($data['customerEmail'])) : null;
        if (! $customer && $email) {
            $customer = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('email', $email)->first();
        }
        if (! $customer && $data['customerPhone']) {
            $customer = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('phone', $data['customerPhone'])
                ->whereRaw('LOWER(name) = ?', [strtolower(trim($data['customerName']))])->first();
        }
        $now = now();
        if ($customer) {
            DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $customer->id)
                ->update(['name' => trim($data['customerName']), 'email' => $email, 'phone' => $data['customerPhone'], 'updatedAt' => $now]);
            $customerId = $customer->id;
        } else {
            $customerId = (string) Str::uuid();
            DB::table('TravelCustomer')->insert(['id' => $customerId, 'accountBookId' => $companyId,
                'name' => trim($data['customerName']), 'email' => $email, 'phone' => $data['customerPhone'], 'createdAt' => $now, 'updatedAt' => $now]);
        }
        $values = ['customerId' => $customerId, 'packageId' => $package->id, 'departureId' => $data['departureId'],
            'requestedDepartureDate' => $data['departureDate'], 'enquiryId' => $data['enquiryId'], 'travelers' => $data['travelers'],
            'adults' => $data['adults'], 'children' => $data['children'], 'childrenWithBed' => $data['childrenWithBed'],
            'childrenWithoutBed' => $data['childrenWithoutBed'], 'infants' => $data['infants'], 'single' => $data['single'],
            'adultUnitPrice' => $categoryPrices['adults'] / 100, 'childWithBedUnitPrice' => $categoryPrices['childrenWithBed'] / 100,
            'childWithoutBedUnitPrice' => $categoryPrices['childrenWithoutBed'] / 100, 'infantUnitPrice' => $categoryPrices['infants'] / 100,
            'singleUnitPrice' => $categoryPrices['single'] / 100,
            'listUnitPrice' => $listCents / 100,
            'discountPerTraveler' => $data['travelers'] > 0 ? round(($listCents * $data['travelers'] - $packageSalesCents) / $data['travelers']) / 100 : 0,
            'extraItems' => json_encode($extras), 'total' => $totalCents / 100, 'commissionType' => $package->commissionType,
            'commissionValue' => $package->commissionValue, 'commissionUnit' => $package->commissionUnit,
            'commissionAmount' => $commission, 'updatedAt' => $now];
        if ($booking) {
            DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $booking->id)->update($values);
            $id = (string) $booking->id;
        } else {
            $id = (string) Str::uuid();
            DB::table('TravelBooking')->insert(['id' => $id, 'accountBookId' => $companyId,
                'reference' => 'AT-'.$now->year.'-'.strtoupper(substr((string) Str::uuid(), 0, 8)),
                'salesUserId' => $userId, 'status' => 'QUOTED', 'commissionStatus' => 'PENDING', ...$values, 'created_by_id' => $userId, 'created_at' => $now->toDateString(), 'createdAt' => $now]);
        }
        if ($data['enquiryId']) {
            DB::table('TravelEnquiry')->where('accountBookId', $companyId)->where('id', $data['enquiryId'])
                ->update(['status' => 'QUOTED', 'updatedAt' => $now]);
        }

        return $id;
    }
}
