<?php

namespace App\Services\Assistant;

use App\Services\Hr\ClaimWorkflowService;
use Illuminate\Support\Facades\DB;

final class AssistantContextBuilder
{
    /** @return array<string, mixed> */
    public function build(AssistantActor $actor, string $message): array
    {
        $term = trim(preg_replace('/[^\pL\pN@._ -]/u', ' ', $message) ?? '');
        $like = '%'.mb_substr($term, 0, 80).'%';
        $context = ['company_id' => $actor->companyId, 'timezone' => 'Asia/Kuala_Lumpur', 'role' => $actor->role,
            'actions' => app(AssistantActionRegistry::class)->names()];
        $context['workflow_guides'] = $this->workflowGuides($actor);
        $context['sql_reporting'] = app(SqlReportService::class)->context($actor, $message);
        if ($actor->allowsPermission('hr.leave.manage') && DB::getSchemaBuilder()->hasTable('AtlasHrSetting')) {
            $raw = DB::table('AtlasHrSetting')->where('accountBookId', $actor->companyId)->where('key', 'leave-policies')->value('data');
            $policies = is_string($raw) ? json_decode($raw, true) : $raw;
            $context['leave_actions'] = ['today' => now('Asia/Kuala_Lumpur')->toDateString(),
                'policies' => collect($policies['policies'] ?? [])->filter(fn ($policy) => ($policy['enabled'] ?? true) !== false)
                    ->map(fn ($policy): array => ['name' => $policy['name'], 'attachment_required' => (bool) ($policy['attachmentRequired'] ?? false)])->values()->all(),
                'confirmation_required' => true, 'backdated_applications' => 'unsupported_policy_not_configured', 'duration' => 'Monday-Friday working days, full days only'];
        }

        if ($actor->allowsPermission('hr.claims.manage') && DB::getSchemaBuilder()->hasTable('AtlasHrSetting')) {
            $workflow = app(ClaimWorkflowService::class);
            $general = $workflow->setting($actor->companyId, 'claims-general');
            $context['claim_actions'] = ['today' => now('Asia/Kuala_Lumpur')->toDateString(),
                'categories' => collect($general['categories'] ?? [])->filter(fn ($category) => ($category['enabled'] ?? true) !== false)->pluck('name')->values()->all(),
                'receipt_required' => (bool) ($general['requireAttachment'] ?? false),
                'mileage_enabled' => (bool) ($general['mileageEnabled'] ?? false), 'mileage_category' => $general['mileageCategory'] ?? null,
                'mileage_rate' => $general['mileageRate'] ?? null,
                'custom_fields' => collect($workflow->setting($actor->companyId, 'claims-custom-fields')['fields'] ?? [])
                    ->filter(fn ($field) => ($field['enabled'] ?? true) !== false)->values()->all(), 'confirmation_required' => true];
        }

        if (in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true) && $actor->allowsPermission('hr.payroll.view')) {
            $context['payroll_actions'] = ['today' => now('Asia/Kuala_Lumpur')->toDateString(), 'confirmation_required' => true];
        }

        if (in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true) && $actor->allowsPermission('travel.bookings.view')) {
            $context['booking_candidates'] = DB::table('TravelBooking as booking')
                ->leftJoin('TravelCustomer as customer', function ($join): void {
                    $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
                })
                ->leftJoin('TravelPackage as package', function ($join): void {
                    $join->on('package.id', '=', 'booking.packageId')->on('package.accountBookId', '=', 'booking.accountBookId');
                })
                ->where('booking.accountBookId', $actor->companyId)
                ->when($actor->role === 'CLERK', fn ($query) => $query->where('booking.salesUserId', $actor->user->id))
                ->where(fn ($query) => $query->where('booking.reference', 'like', $like)->orWhere('customer.name', 'like', $like)
                    ->orWhere('package.name', 'like', $like))
                ->orderByDesc('booking.createdAt')->limit(8)
                ->get(['booking.reference', 'booking.status', 'customer.name as customer', 'package.name as package', 'booking.requestedDepartureDate'])
                ->map(fn (object $row): array => (array) $row)->all();
        }

        if (in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true) && $actor->allowsPermission('travel.packages.view')) {
            $context['package_candidates'] = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('active', true)
                ->where(fn ($query) => $query->where('name', 'like', $like)->orWhere('destination', 'like', $like))
                ->orderBy('name')->limit(8)->get(['name', 'destination', 'durationDays', 'listPrice'])->map(fn (object $row): array => (array) $row)->all();
        }

        if (in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true) && $actor->allowsPermission('hr.employees.view')) {
            $context['employee_candidates'] = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('employmentStatus', 'ACTIVE')
                ->where(fn ($query) => $query->where('fullName', 'like', $like)->orWhere('employeeNo', 'like', $like))
                ->when($actor->role === 'CLERK', fn ($query) => $query->where(fn ($scope) => $scope->where('userId', $actor->user->id)->orWhere('managerUserId', $actor->user->id)))
                ->limit(8)->get(['fullName', 'employeeNo'])->map(fn (object $row): array => (array) $row)->all();
        }

        return $context;
    }

    /** @return list<array{module: string, workflow: string, steps: list<string>, url: string}> */
    private function workflowGuides(AssistantActor $actor): array
    {
        $guides = [
            ['permission' => 'dashboard.view', 'module' => 'Dashboard', 'workflow' => 'Daily dashboard review',
                'steps' => ['Review the role-specific activity and items needing attention.', 'Open linked Travel, Finance or HR records and complete the next permitted step.'], 'route' => 'dashboard'],
            ['permission' => 'travel.enquiries.view', 'module' => 'Travel', 'workflow' => 'Enquiry to booking',
                'steps' => ['Capture and follow up an enquiry.', 'Prepare a quotation from Bookings.', 'Share the customer acceptance link; the customer reviews, signs and accepts.', 'Confirm the accepted booking.', 'Complete passenger details and record receipts.', 'Review tour costing, supplier allotments, reminders and commission as needed.'], 'route' => 'modules.show', 'parameters' => ['module' => 'travel']],
            ['permission' => 'travel.tour-load.view', 'module' => 'Travel', 'workflow' => 'Departure costing and supplier allotments',
                'steps' => ['Open Tour Load and select a departure.', 'Add the cost components and supplier allotments.', 'Review break-even and margin against confirmed passengers.', 'Track release deadlines and update costs when supplier or exchange-rate information changes.'], 'route' => 'travel.tour-load'],
            ['permission' => 'finance.invoices.view', 'module' => 'Finance', 'workflow' => 'Customer invoicing and receipts',
                'steps' => ['Create or review a customer invoice.', 'Record a customer receipt and allocate it to the invoice.', 'Review the remaining balance and due date.', 'Use MyInvois when the invoice is ready for electronic submission.'], 'route' => 'finance.overview'],
            ['permission' => 'finance.supplier-bills.view', 'module' => 'Finance', 'workflow' => 'Supplier bills and payments',
                'steps' => ['Maintain the supplier record.', 'Enter the supplier bill and verify its due date and amount.', 'Record a supplier payment and review the outstanding balance.'], 'route' => 'finance.overview'],
            ['permission' => 'finance.banks.view', 'module' => 'Bank', 'workflow' => 'Cash, transfers and reconciliation',
                'steps' => ['Set up the bank or cash account and its ledger code.', 'Record cash payments and cash receipts, or transfer funds between accounts.', 'Start a bank reconciliation with the statement closing balance.', 'Import or match statement lines and resolve unmatched differences.', 'Complete the reconciliation when the difference is zero.'], 'route' => 'finance.reconciliations.index'],
            ['permission' => 'hr.employees.view', 'module' => 'HR', 'workflow' => 'Employee lifecycle and payroll',
                'steps' => ['Set up employee details and statutory information.', 'Capture attendance, overtime, leave and claims.', 'Prepare or import payroll figures and review statutory deductions.', 'Approve the payroll run, then prepare the yearly statutory forms.'], 'route' => 'modules.show', 'parameters' => ['module' => 'hr']],
            ['permission' => 'marketing.materials.view', 'module' => 'Atlas Marketing', 'workflow' => 'Marketing materials',
                'steps' => ['Choose a package or campaign brief.', 'Generate a draft marketing material.', 'Review the content and image, then download or share it.'], 'route' => 'modules.show', 'parameters' => ['module' => 'marketing']],
            ['permission' => 'users.users.view', 'module' => 'Users', 'workflow' => 'Users and access',
                'steps' => ['Create or update the user account.', 'Assign the appropriate role.', 'Review the role permissions and confirm the user has only the access required.'], 'route' => 'administration.users.index'],
            ['permission' => 'settings.company.view', 'module' => 'Settings', 'workflow' => 'Company setup',
                'steps' => ['Maintain the company profile and statutory identifiers.', 'Set up branches and company-specific preferences.', 'Review connected integrations and account settings.'], 'route' => 'settings.company-profile'],
        ];

        return collect($guides)->filter(fn (array $guide): bool => $actor->allowsPermission($guide['permission']))
            ->map(fn (array $guide): array => [
                'module' => $guide['module'],
                'workflow' => $guide['workflow'],
                'steps' => $guide['steps'],
                'url' => route($guide['route'], $guide['parameters'] ?? [], false),
            ])->values()->all();
    }
}
