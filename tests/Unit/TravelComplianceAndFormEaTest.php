<?php

namespace Tests\Unit;

use App\Services\FormEaAggregationService;
use App\Services\LhdnPcbCalculator2026;
use App\Services\MalaysiaStatutoryDeductionService;
use App\Services\SelfBilledEInvoiceService;
use App\Services\TravelEInvoiceComplianceService;
use App\Services\TravelTaxMatrixService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TravelComplianceAndFormEaTest extends TestCase
{
    public function test_form_ea_aggregates_twelve_approved_periods_with_decimal_exactness_without_database(): void
    {
        $ledger = [];
        for ($month = 1; $month <= 12; $month++) {
            $ledger[] = [
                'month' => $month,
                'approved' => true,
                'amounts' => [
                    'basicSalary' => '5000.10', 'allowances' => '100.20', 'commission' => '50.05',
                    'bonus' => '0.00', 'overtime' => '0.00', 'benefitsInKind' => '0.00',
                    'livingAccommodation' => '0.00', 'gratuity' => '0.00', 'taxBorneByEmployer' => '0.00',
                    'taxExemptRemuneration' => '0.00', 'employeeEpf' => '550.01', 'employeeSocso' => '24.75',
                    'employeeEis' => '10.00', 'pcb' => '100.00', 'cp38' => '0.00',
                ],
            ];
        }

        $result = (new FormEaAggregationService)->aggregate(2026, $ledger);

        self::assertSame(12, $result['periodsIncluded']);
        self::assertSame('60001.20', $result['totals']['basicSalary']);
        self::assertSame('1202.40', $result['totals']['allowances']);
        self::assertSame('600.60', $result['totals']['commission']);
        self::assertSame('6600.12', $result['totals']['employeeEpf']);
    }

    public function test_form_ea_rejects_incomplete_or_unapproved_payroll(): void
    {
        $service = new FormEaAggregationService;
        $this->expectException(InvalidArgumentException::class);

        $service->aggregate(2026, [['month' => 1, 'approved' => false, 'amounts' => []]]);
    }

    public function test_air_ticket_components_are_split_per_passenger_and_not_consolidated(): void
    {
        $booking = [
            'items' => [
                ['id' => 'flight-a', 'componentType' => 'FLIGHT', 'passengerId' => 'pax-a', 'amount' => '900.00'],
                ['id' => 'flight-b', 'componentType' => 'FLIGHT', 'passengerId' => 'pax-b', 'amount' => '900.00'],
                ['id' => 'hotel-a', 'componentType' => 'HOTEL', 'passengerId' => 'pax-a', 'amount' => '300.00'],
            ],
            'passengers' => [
                ['id' => 'pax-a', 'buyer' => ['name' => 'A']],
                ['id' => 'pax-b', 'buyer' => ['name' => 'B']],
            ],
        ];

        $documents = (new TravelEInvoiceComplianceService)->documentsForBooking($booking);

        self::assertCount(3, $documents);
        self::assertTrue($documents[0]['individual']);
        self::assertSame('AIR_TICKET', $documents[0]['documentKind']);
        self::assertSame(['flight-a'], array_column($documents[0]['items'], 'id'));
        self::assertSame(['flight-b'], array_column($documents[1]['items'], 'id'));
        self::assertSame('TRAVEL_PACKAGE', $documents[2]['documentKind']);
        self::assertSame(['hotel-a'], array_column($documents[2]['items'], 'id'));
    }

    public function test_flight_bearing_booking_without_passenger_parties_cannot_create_a_consolidated_invoice(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TravelEInvoiceComplianceService)->documentsForBooking([
            'buyer' => ['name' => 'Group buyer'],
            'items' => [['id' => 'flight-a', 'componentType' => 'FLIGHT', 'amount' => '900.00']],
            'passengers' => [],
        ]);
    }

    public function test_self_billed_document_uses_lhdn_document_type_eleven_and_validates_foreign_scenario(): void
    {
        $document = (new SelfBilledEInvoiceService)->build(
            ['name' => 'Atlas Travel Sdn Bhd', 'tin' => 'C1234567890', 'msicCode' => '79110', 'currency' => 'MYR'],
            ['name' => 'Overseas DMC', 'tin' => 'DMC-TIN', 'countryCode' => 'THA', 'eligibleScenario' => 'IMPORT_OF_SERVICES'],
            [['description' => 'Ground transfer', 'quantity' => '1', 'unitPrice' => '100.10', 'subtotal' => '100.10', 'taxAmount' => '0.00', 'taxTypeCode' => '06']],
            'SB-2026-0001', '2026-09-12', '2026-10-01'
        );

        self::assertSame('11', $document['myInvoisDocument']['Invoice'][0]['InvoiceTypeCode'][0]['_']);
        self::assertSame('100.10', $document['myInvoisDocument']['Invoice'][0]['LegalMonetaryTotal'][0]['PayableAmount'][0]['_']);
        self::assertSame('2026-10-31', $document['atlasCompliance']['submitBy']);
    }

    public function test_tax_matrix_requires_documented_exemption_instead_of_inferring_it_from_destination(): void
    {
        $service = new TravelTaxMatrixService;
        $this->expectException(InvalidArgumentException::class);

        $service->resolve('TRAVEL_AGENCY', 'E');
    }

    public function test_lhdn_2026_resident_mtd_formula_matches_the_annualized_example_using_cents(): void
    {
        $result = (new LhdnPcbCalculator2026)->calculate([
            'residency' => 'RESIDENT', 'taxCategory' => 1, 'month' => 1,
            'priorNetRemuneration' => '0.00', 'priorEpf' => '0.00', 'normalRemuneration' => '5500.00',
            'normalEpf' => '605.00', 'projectedMonthlyNormal' => '5500.00', 'priorPcb' => '0.00',
            'priorZakat' => '0.00', 'currentZakat' => '0.00',
            'qualifyingChildRelief' => '6000.00',
        ]);

        self::assertSame('110.00', $result['pcb']);
        self::assertSame('47000.07', $result['annualChargeableIncome']);
    }

    public function test_nonresident_pcb_is_thirty_percent_of_taxable_remuneration(): void
    {
        $result = (new LhdnPcbCalculator2026)->calculate([
            'residency' => 'NON_RESIDENT', 'taxCategory' => 1, 'month' => 1,
            'priorNetRemuneration' => '0.00', 'priorEpf' => '0.00', 'normalRemuneration' => '3000.00',
            'normalEpf' => '0.00', 'projectedMonthlyNormal' => '0.00',
        ]);

        self::assertSame('900.00', $result['pcb']);
    }

    public function test_malaysian_epf_and_perkeso_estimates_use_decimal_schedules_and_require_eligibility(): void
    {
        $result = (new MalaysiaStatutoryDeductionService)->calculate('5000.00', [
            'age' => 30, 'citizenship' => 'MY', 'socsoEligible' => true, 'eisEligible' => true,
            'socsoCategory' => 'FIRST', 'epfMemberSince' => '2020-01-01', 'epfEmployeeRate' => 11,
        ], 2026, 10);

        self::assertSame('550.00', $result['epfEmployee']);
        self::assertSame('650.00', $result['epfEmployer']);
        self::assertSame('24.75', $result['socsoEmployee']);
        self::assertSame('9.90', $result['eisEmployee']);
    }

    public function test_kwsp_uses_the_official_wage_band_method_for_regular_salaries(): void
    {
        $result = (new MalaysiaStatutoryDeductionService)->calculate('3250.00', [
            'age' => 30, 'citizenship' => 'MY', 'socsoEligible' => false, 'eisEligible' => false,
        ], 2026, 10);

        self::assertSame('359.00', $result['epfEmployee']);
        self::assertSame('424.00', $result['epfEmployer']);
    }

    public function test_kwsp_uses_direct_percentage_only_above_twenty_thousand_ringgit(): void
    {
        $result = (new MalaysiaStatutoryDeductionService)->calculate('21250.00', [
            'age' => 30, 'citizenship' => 'MY', 'socsoEligible' => false, 'eisEligible' => false,
        ], 2026, 10);

        self::assertSame('2338.00', $result['epfEmployee']);
        self::assertSame('2550.00', $result['epfEmployer']);
    }
}
