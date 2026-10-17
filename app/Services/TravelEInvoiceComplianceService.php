<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Applies Malaysia's travel-specific invoicing boundary before a MyInvois payload
 * is created. It deliberately does not decide taxability from destination alone.
 */
final class TravelEInvoiceComplianceService
{
    /** @param array<string, mixed> $booking
     * @return list<array{buyer: array<string, mixed>, items: list<array<string, mixed>>, individual: bool}>
     */
    public function documentsForBooking(array $booking): array
    {
        $items = $booking['items'] ?? [];
        if (! is_array($items)) {
            throw new InvalidArgumentException('Booking items must be an array.');
        }
        if ($items === []) {
            throw new InvalidArgumentException('A travel e-Invoice requires at least one booking item.');
        }
        foreach ($items as $index => $item) {
            if (! is_array($item) || ! is_string($item['componentType'] ?? null) || trim($item['componentType']) === '') {
                throw new InvalidArgumentException("Booking item {$index} must include a component type.");
            }
        }

        $flightItems = array_values(array_filter($items, static fn (array $item): bool => strtoupper(trim($item['componentType'])) === 'FLIGHT'));
        $otherItems = array_values(array_filter($items, static fn (array $item): bool => strtoupper(trim($item['componentType'])) !== 'FLIGHT'));
        $passengers = $booking['passengers'] ?? [];
        if (! is_array($passengers)) {
            throw new InvalidArgumentException('Booking passengers must be an array.');
        }

        if ($flightItems === []) {
            $buyer = $booking['buyer'] ?? null;
            if (! is_array($buyer)) {
                throw new InvalidArgumentException('A booking buyer is required.');
            }

            return [['buyer' => $buyer, 'items' => array_values($items), 'individual' => false]];
        }

        if ($passengers === []) {
            throw new InvalidArgumentException('Flight-bearing bookings require a separate buyer/passenger record for every individual e-Invoice.');
        }

        $passengersById = [];
        $documents = [];
        foreach ($passengers as $passenger) {
            if (! is_array($passenger) || empty($passenger['id']) || isset($passengersById[(string) $passenger['id']])) {
                throw new InvalidArgumentException('Every flight passenger requires a stable passenger ID.');
            }
            $passengersById[(string) $passenger['id']] = $passenger;
        }

        foreach ($flightItems as $item) {
            $passengerId = (string) ($item['passengerId'] ?? '');
            if (empty($item['id']) || $passengerId === '' || ! isset($passengersById[$passengerId])) {
                throw new InvalidArgumentException('Every individual flight ticket must have its own stable ID and passenger assignment.');
            }
            $passenger = $passengersById[$passengerId];
            $documents[] = ['buyer' => $passenger['buyer'] ?? $passenger, 'items' => [$item], 'individual' => true, 'documentKind' => 'AIR_TICKET'];
        }

        $packageItemsByPassenger = [];
        $bookingLevelItems = [];
        foreach ($otherItems as $item) {
            $passengerId = isset($item['passengerId']) ? (string) $item['passengerId'] : '';
            if ($passengerId !== '') {
                if (! isset($passengersById[$passengerId])) {
                    throw new InvalidArgumentException('A package component references a passenger outside this booking.');
                }
                $packageItemsByPassenger[$passengerId][] = $item;
            } else {
                $bookingLevelItems[] = $item;
            }
        }
        foreach ($packageItemsByPassenger as $passengerId => $passengerItems) {
            $passenger = $passengersById[$passengerId];
            $documents[] = ['buyer' => $passenger['buyer'] ?? $passenger, 'items' => $passengerItems, 'individual' => true, 'documentKind' => 'TRAVEL_PACKAGE'];
        }
        if ($bookingLevelItems !== []) {
            $buyer = $booking['buyer'] ?? null;
            if (! is_array($buyer)) {
                throw new InvalidArgumentException('Unassigned non-flight package components require a booking buyer.');
            }
            $documents[] = ['buyer' => $buyer, 'items' => $bookingLevelItems, 'individual' => true, 'documentKind' => 'TRAVEL_PACKAGE'];
        }

        return $documents;
    }

    /** @param array<string, mixed> $supplier @param array<string, mixed> $buyer
     * @param  list<array<string, mixed>>  $items  @return array<string, mixed>
     */
    public function selfBilledInvoicePayload(array $supplier, array $buyer, array $items, string $issueDate, string $reference): array
    {
        if (($supplier['countryCode'] ?? 'MYS') === 'MYS') {
            throw new InvalidArgumentException('Self-billed invoice workflow is restricted to eligible foreign suppliers; verify the statutory self-billing scenario first.');
        }
        if ($items === []) {
            throw new InvalidArgumentException('A self-billed invoice requires at least one service or purchase line.');
        }

        return [
            'documentTypeCode' => '11',
            'documentType' => 'self-billed-invoice',
            'reference' => $reference,
            'issueDate' => $issueDate,
            'supplier' => $supplier,
            'buyer' => $buyer,
            'items' => array_values($items),
            'evidence' => [
                'scenario' => 'IMPORTATION_OF_SERVICES_REQUIRES_CONFIRMATION',
                'supplierInvoiceReceivedAt' => $supplier['invoiceReceivedAt'] ?? null,
                'paymentMadeAt' => $supplier['paymentMadeAt'] ?? null,
            ],
        ];
    }
}
