<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AtlasHrDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        $company = DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->first(['id']);
        if ($company === null) {
            throw new \RuntimeException('Run AtlasLocalCompanySeeder before AtlasHrDefaultsSeeder.');
        }

        $defaults = [
            'leave-general' => ['yearStartMonth' => 1, 'customMessage' => '', 'notifyEmployee' => false, 'notifyManager' => false, 'sharedCalendar' => 'EVERYONE', 'includeTerminated' => false, 'allowCarryForwardRequest' => false],
            'leave-policies' => ['accrualBasis' => 'full', 'roundingDirection' => 'down', 'roundingUnit' => 0.5, 'minimumNoticeDays' => 0, 'policies' => [['name' => 'Annual', 'entitlementDays' => 8, 'attachmentRequired' => false, 'enabled' => true], ['name' => 'Sick', 'entitlementDays' => 14, 'attachmentRequired' => false, 'enabled' => true]]],
            'leave-approval' => ['enabled' => true, 'supervisors' => [], 'steps' => [['role' => 'DIRECT_MANAGER'], ['role' => 'ADMIN']], 'requireReason' => false],
            'payroll-general' => ['signatoryUserId' => '', 'standardHours' => 8, 'showZeroNetPay' => false, 'showSignature' => false, 'hrdfApplicable' => false, 'hrdfPercent' => 1, 'asnbApplicable' => false, 'cyclesPerMonth' => 1],
            'payroll-epf' => ['employerRateMode' => 'standard', 'employerAddOnPercent' => 0, 'voluntaryExcessMethod' => 'table-minimum'],
            'payroll-overtime' => ['normalRate' => 1.5, 'publicHolidayRate' => 2, 'extraRate' => 3, 'customRates' => [], 'workingDaysPerMonth' => 26, 'wagesBasis' => 'salary-allowance', 'rounding' => 'none'],
            'payroll-payslip' => ['format' => 'A4_NO_YTD', 'enableSignature' => false, 'showOvertime' => false, 'showLeaveBalance' => false, 'includePaymentDate' => false, 'includeCutoffPeriod' => false, 'showEpfAddon' => false, 'showHrdf' => true, 'showRemarks' => false, 'includeRecommendationEmail' => true, 'allPayslipsDelivery' => 'email'],
            'claims-general' => ['requireAttachment' => false, 'mileageEnabled' => false, 'mileageCategory' => '', 'mileageRate' => 0, 'limitCutoffDay' => 1, 'categories' => [['name' => 'Travel', 'transactionLimit' => 0, 'monthlyLimit' => 0, 'yearlyLimit' => 0, 'enabled' => true]]],
            'claims-custom-fields' => ['fields' => []],
            'claims-approval' => ['enabled' => true, 'supervisors' => [], 'steps' => [['role' => 'DIRECT_MANAGER'], ['role' => 'ADMIN']], 'requireReason' => false],
            'attendance-general' => ['autoApproveClockOut' => false, 'standardHours' => 8, 'weekendDays' => [0, 6], 'timeRoundingMinutes' => 0, 'allowManualEntry' => true],
            'attendance-visits' => ['clockInStart' => '', 'clockInEnd' => '', 'clockOutStart' => '', 'clockOutEnd' => '', 'lateGraceMinutes' => 0, 'requireNoteForManualEntry' => true, 'allowRemoteClockIn' => true],
        ];

        DB::transaction(function () use ($company, $defaults): void {
            foreach ($defaults as $key => $data) {
                DB::table('AtlasHrSetting')->insertOrIgnore([
                    'id' => (string) Str::uuid(),
                    'accountBookId' => $company->id,
                    'key' => $key,
                    'data' => json_encode($data, JSON_THROW_ON_ERROR),
                    'updatedAt' => now(),
                ]);
            }
        });

        $this->command?->info('Local Atlas HR defaults are ready.');
    }
}
