<?php

namespace App\Services;

use InvalidArgumentException;

final class TravelTaxMatrixService
{
    public const TRAVEL_AGENCY_MSIC = '79110';

    /** @return array{msicCode: string, taxTypeCode: string, exemptionReason: ?string} */
    public function resolve(string $operation, string $configuredTaxType, ?string $documentedExemptionReason = null): array
    {
        if (! in_array($operation, ['TRAVEL_AGENCY', 'TOUR_OPERATOR', 'OTHER'], true)) {
            throw new InvalidArgumentException('Select a supported, verified business activity.');
        }
        if (! in_array($configuredTaxType, ['01', '02', '03', '04', '05', '06', 'E'], true)) {
            throw new InvalidArgumentException('The configured MyInvois tax type is invalid.');
        }
        if ($configuredTaxType === 'E' && trim((string) $documentedExemptionReason) === '') {
            throw new InvalidArgumentException('An exemption code requires the applicable documented exemption basis. Destination alone is not evidence of exemption.');
        }

        return [
            'msicCode' => $operation === 'TRAVEL_AGENCY' ? self::TRAVEL_AGENCY_MSIC : '',
            'taxTypeCode' => $configuredTaxType,
            'exemptionReason' => $configuredTaxType === 'E' ? trim((string) $documentedExemptionReason) : null,
        ];
    }
}
