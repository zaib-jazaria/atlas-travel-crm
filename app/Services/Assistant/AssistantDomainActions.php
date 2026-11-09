<?php

namespace App\Services\Assistant;

use App\Services\Finance\GeneralLedgerService;
use App\Services\Hr\LeaveWorkflowService;
use App\Services\Travel\BookingConfirmationService;
use App\Services\Travel\BookingQuotationService;
use App\Services\Travel\QuoteLinkIssuer;
use App\Services\Travel\TravelDepositAllocationService;
use App\Support\AccessPermissions;
use App\Support\AtlasResources;
use App\Support\TravelReceiptPosting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AssistantDomainActions
{
    public function __construct(
        private BookingQuotationService $quotations,
        private QuoteLinkIssuer $quoteLinks,
        private BookingConfirmationService $confirmation,
        private LeaveWorkflowService $leave,
        private AssistantClaimActions $claims,
        private AssistantPayrollActions $payroll,
        private TravelReceiptPosting $receipts,
        private AssistantTravelPackageActions $travelPackages,
        private AssistantTravelContactActions $travelContacts,
        private AssistantTravelWorkflowActions $travelWorkflows,
        private TravelDepositAllocationService $depositAllocations,
    ) {}

    public function authorize(string $name, AssistantActor $actor, array $arguments): void
    {
        abort_unless($actor->allowsPermission('use-assistant'), 403);
        if ($name === 'travel.workflow.read.v1') {
            $this->travelWorkflows->authorizeRead($actor, $arguments);

            return;
        }
        if ($name === 'travel.workflow.prepare.v1') {
            $this->travelWorkflows->authorizeWrite($actor, $arguments);

            return;
        }
        if (str_starts_with($name, 'package.')) {
            $this->travelPackages->authorize($name, $actor);

            return;
        }
        if (in_array($name, ['travel.enquiry.save.v1', 'travel.traveller.save.v1'], true)) {
            $this->travelContacts->authorize($name, $actor, $arguments);

            return;
        }
        $permission = match ($name) {
            'booking.search.v1', 'booking.details.v1' => 'travel.bookings.view',
            'booking.create_quote.v1', 'booking.update_quote.v1', 'booking.confirm.v1', 'booking.share_quote_whatsapp.v1' => 'travel.bookings.manage',
            'payment.outstanding.v1' => 'travel.payments.view',
            'payment.record_receipt.v1' => 'travel.payments.manage',
            'payment.allocate_deposit.v1' => 'travel.payments.manage',
            'leave.balance.v1', 'leave.pending.v1' => 'hr.leave.view',
            'leave.apply.v1' => 'hr.leave.manage',
            'leave.decide.v1' => 'hr.leave.'.AccessPermissions::decisionAction($arguments['decision'] ?? null),
            'claim.apply.v1' => 'hr.claims.manage',
            'claim.decide.v1' => 'hr.claims.'.AccessPermissions::decisionAction($arguments['decision'] ?? null),
            'payroll.list.v1' => 'hr.payroll.view',
            'payroll.period.open.v1', 'payroll.line.save.v1' => 'hr.payroll.manage',
            default => 'use-assistant',
        };
        abort_unless($actor->allowsPermission($permission), 403);
        if (in_array($name, ['assistant.help.v1', 'assistant.unsupported.v1', 'booking.search.v1', 'booking.details.v1', 'leave.balance.v1', 'payroll.list.v1'], true)) {
            if ($name === 'payroll.list.v1') {
                abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
            }

            return;
        }
        if ($name === 'work.attention.v1') {
            $scope = (string) ($arguments['scope'] ?? 'all');
            abort_unless(in_array($scope, ['all', 'travel_reminders', 'leave_requests', 'claims', 'unpaid_invoices', 'supplier_bills', 'payroll', 'bank_reconciliation', 'commissions', 'attendance'], true), 422);
            $permission = match ($scope) {
                'travel_reminders' => 'travel.reminders.view', 'leave_requests' => 'hr.leave.view',
                'claims' => 'hr.claims.view', 'unpaid_invoices' => 'finance.invoices.view', 'supplier_bills' => 'finance.supplier-bills.view', 'payroll' => 'hr.payroll.view',
                'bank_reconciliation' => 'finance.banks.view', 'commissions' => 'travel.commissions.view', 'attendance' => 'hr.attendance.view', default => null,
            };
            abort_unless($permission === null || $actor->allowsPermission($permission), 403);

            return;
        }
        if ($name === 'module.records.v1') {
            $module = (string) ($arguments['module'] ?? '');
            $resource = (string) ($arguments['resource'] ?? '');
            $definition = AtlasResources::definition($module, $resource);
            abort_unless($definition && in_array($actor->role, $definition['roles'], true), 403);
            abort_unless($actor->allowsPermission($this->resourceViewPermission($module, $resource)), 403);

            return;
        }
        if ($name === 'payment.outstanding.v1') {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);

            return;
        }
        if ($actor->role === 'VIEWER') {
            abort(403);
        }
        if (in_array($name, ['booking.create_quote.v1', 'booking.update_quote.v1', 'booking.confirm.v1', 'booking.share_quote_whatsapp.v1'], true)) {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
        }
        if ($name === 'payment.record_receipt.v1') {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
        }
        if ($name === 'payment.allocate_deposit.v1') {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        }
        if ($name === 'leave.pending.v1' || $name === 'leave.decide.v1') {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
        }
        if (in_array($name, ['leave.apply.v1', 'claim.apply.v1', 'claim.decide.v1'], true)) {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
        }
        if (in_array($name, ['payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        }
    }

    /** @return array<string, mixed> */
    public function validate(string $name, AssistantActor $actor, array $arguments, ?string $messageId): array
    {
        if ($name === 'travel.workflow.prepare.v1') {
            return $this->travelWorkflows->validate($actor, $arguments);
        }
        if (str_starts_with($name, 'package.')) {
            return $this->travelPackages->validate($name, $actor, $arguments);
        }
        if (in_array($name, ['travel.enquiry.save.v1', 'travel.traveller.save.v1'], true)) {
            return $this->travelContacts->validate($name, $actor, $arguments);
        }
        if (in_array($name, ['payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
            return $this->payroll->validate($name, $actor, $arguments);
        }
        if (str_starts_with($name, 'claim.')) {
            return $this->claims->validate($name, $actor, $arguments, $messageId);
        }
        $arguments = array_intersect_key($arguments, array_flip(match ($name) {
            'booking.search.v1', 'booking.details.v1', 'payment.outstanding.v1' => ['query', 'bookingReference'],
            'work.attention.v1' => ['scope'],
            'module.records.v1' => ['module', 'resource', 'query', 'status'],
            'leave.balance.v1' => ['employeeName'], 'booking.create_quote.v1' => ['customerName', 'customerEmail', 'customerPhone', 'packageName', 'packageId', 'departureDate', 'departureId', 'travelers', 'sellUnitPrice', 'extraItems', 'enquiryId', 'enquiryReference'],
            'booking.update_quote.v1' => ['bookingId', 'bookingReference', 'customerName', 'customerEmail', 'customerPhone', 'packageName', 'packageId', 'departureDate', 'departureId', 'travelers', 'sellUnitPrice', 'extraItems', 'enquiryId'],
            'booking.confirm.v1' => ['bookingReference', 'bookingId'],
            'booking.share_quote_whatsapp.v1' => ['bookingReference', 'bookingId', 'channel', 'customerEmail', 'customerPhone'],
            'payment.record_receipt.v1' => ['bookingReference', 'amount', 'date', 'method', 'reference', 'notes', 'attachmentId'],
            'payment.allocate_deposit.v1' => ['depositId', 'depositNumber', 'bookingId', 'bookingReference', 'amount'],
            'leave.apply.v1' => ['employeeId', 'employeeName', 'leaveType', 'startDate', 'endDate', 'reason', 'attachmentId', 'halfDay'],
            'leave.decide.v1' => ['employeeName', 'leaveType', 'startDate', 'decision', 'requestId', 'reason'],
            default => [],
        }));

        return match ($name) {
            'booking.create_quote.v1' => $this->validateQuote($actor, $arguments),
            'booking.update_quote.v1' => $this->validateQuoteUpdate($actor, $arguments),
            'booking.confirm.v1' => $this->validateConfirm($actor, $arguments),
            'booking.share_quote_whatsapp.v1' => $this->validateShareQuote($actor, $arguments),
            'payment.record_receipt.v1' => $this->validateReceipt($actor, $arguments, $messageId),
            'payment.allocate_deposit.v1' => $this->validateDepositAllocation($actor, $arguments),
            'leave.apply.v1' => $this->validateLeave($actor, $arguments, $messageId),
            'leave.decide.v1' => $this->validateLeaveDecision($actor, $arguments),
            default => $arguments,
        };
    }

    /** @return array<string, mixed> */
    public function preview(string $name, AssistantActor $actor, array $arguments): array
    {
        if ($name === 'travel.workflow.prepare.v1') {
            return $this->travelWorkflows->preview($arguments);
        }
        if (str_starts_with($name, 'package.')) {
            return $this->travelPackages->preview($name, $arguments);
        }
        if (in_array($name, ['travel.enquiry.save.v1', 'travel.traveller.save.v1'], true)) {
            return $this->travelContacts->preview($name, $arguments);
        }
        if (in_array($name, ['payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
            return $this->payroll->preview($name, $arguments);
        }
        if (str_starts_with($name, 'claim.')) {
            return $this->claims->preview($name, $actor, $arguments);
        }

        return match ($name) {
            'booking.create_quote.v1' => $this->quotePreview($actor, $arguments),
            'booking.update_quote.v1' => $this->quoteUpdatePreview($actor, $arguments),
            'booking.confirm.v1' => $this->confirmPreview($actor, $arguments),
            'booking.share_quote_whatsapp.v1' => $this->shareQuotePreview($actor, $arguments),
            'payment.record_receipt.v1' => $this->receiptPreview($actor, $arguments),
            'payment.allocate_deposit.v1' => $this->depositAllocationPreview($actor, $arguments),
            'leave.apply.v1' => $this->leavePreview($actor, $arguments),
            'leave.decide.v1' => $this->leaveDecisionPreview($actor, $arguments),
            default => ['title' => 'Review action', 'summary' => 'Atlas will validate the requested change before execution.'],
        };
    }

    /** @return array<string, mixed> */
    public function fingerprint(string $name, AssistantActor $actor, array $arguments): array
    {
        if ($name === 'travel.workflow.prepare.v1') {
            return $this->travelWorkflows->fingerprint($actor, $arguments);
        }
        if (str_starts_with($name, 'package.')) {
            return $this->travelPackages->fingerprint($name, $actor, $arguments);
        }
        if (in_array($name, ['travel.enquiry.save.v1', 'travel.traveller.save.v1'], true)) {
            return $this->travelContacts->fingerprint($name, $actor, $arguments);
        }
        if (in_array($name, ['payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
            return $this->payroll->fingerprint($name, $actor, $arguments);
        }
        if (str_starts_with($name, 'claim.')) {
            return $this->claims->fingerprint($name, $actor, $arguments);
        }
        if ($name === 'booking.update_quote.v1') {
            $booking = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $arguments['bookingId'])->first();

            return ['action' => $name, 'target_id' => $booking->id ?? null,
                'target_hash' => $booking ? hash('sha256', json_encode((array) $booking)) : null,
                'quote_revision' => $booking ? DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)->orderByDesc('version')->value('status') : null];
        }
        if ($name === 'booking.create_quote.v1') {
            $package = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $arguments['packageId'] ?? '')->first();
            $departure = ! empty($arguments['departureId']) ? DB::table('TravelDeparture')->where('accountBookId', $actor->companyId)
                ->where('id', $arguments['departureId'])->first() : null;

            return ['action' => $name, 'package_id' => $package->id ?? null,
                'package_hash' => $package ? hash('sha256', json_encode((array) $package)) : null,
                'departure_id' => $departure->id ?? null, 'departure_hash' => $departure ? hash('sha256', json_encode((array) $departure)) : null];
        }
        if ($name === 'payment.allocate_deposit.v1') {
            $deposit = DB::table('TravelUnallocatedDeposit')->where('accountBookId', $actor->companyId)->where('id', $arguments['depositId'])->first();
            $booking = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $arguments['bookingId'])->first();
            $invoice = $booking?->financeInvoiceId ? DB::table('CustomerInvoice')->where('accountBookId', $actor->companyId)->where('id', $booking->financeInvoiceId)->first() : null;

            return ['action' => $name, 'deposit_hash' => $deposit ? hash('sha256', json_encode((array) $deposit)) : null,
                'booking_hash' => $booking ? hash('sha256', json_encode((array) $booking)) : null,
                'invoice_hash' => $invoice ? hash('sha256', json_encode((array) $invoice)) : null,
                'applied_amount' => $deposit ? (string) DB::table('CustomerPaymentApplication')->where('paymentId', $deposit->financePaymentId)->sum('amount') : null];
        }
        $row = match ($name) {
            'booking.confirm.v1', 'booking.share_quote_whatsapp.v1' => DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $arguments['bookingId'])->first(),
            'payment.record_receipt.v1' => DB::table('CustomerInvoice')->where('accountBookId', $actor->companyId)->where('id', $arguments['invoiceId'])->first(),
            'leave.apply.v1' => DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('id', $arguments['employeeId'])->first(),
            'leave.decide.v1' => DB::table('AtlasHrLeaveRequest')->where('accountBookId', $actor->companyId)->where('id', $arguments['requestId'])->first(),
            default => null,
        };
        $revision = match ($name) {
            'booking.confirm.v1' => ['quote_revision' => DB::table('TravelQuoteRevision')->where('bookingId', $arguments['bookingId'])->orderByDesc('version')->value('status')],
            'booking.share_quote_whatsapp.v1' => ['quote_revision' => DB::table('TravelQuoteRevision')->where('bookingId', $arguments['bookingId'])->orderByDesc('version')->value('status'),
                'channel' => $arguments['channel'] ?? 'whatsapp', 'requested_email' => $arguments['customerEmail'] ?? null,
                'requested_phone' => $arguments['customerPhone'] ?? null,
                'customer_contact_hash' => (function () use ($actor, $arguments): ?string {
                    $booking = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $arguments['bookingId'])->first(['customerId']);
                    $customer = $booking ? DB::table('TravelCustomer')->where('accountBookId', $actor->companyId)->where('id', $booking->customerId)->first(['email', 'phone']) : null;

                    return $customer ? hash('sha256', json_encode(['email' => $customer->email, 'phone' => $customer->phone])) : null;
                })()],
            'payment.record_receipt.v1' => ['balance_cents' => $row ? GeneralLedgerService::toCents((string) $row->balance) : null],
            'leave.apply.v1' => ['employment_status' => $row->employmentStatus ?? null, 'start_date' => $row->startDate ?? null],
            'leave.decide.v1' => ['status' => $row->status ?? null, 'approval_step' => $row->approvalStep ?? null],
            default => [],
        };

        if (in_array($name, ['leave.apply.v1', 'leave.decide.v1'], true)) {
            $revision['settings_hash'] = hash('sha256', json_encode(DB::table('AtlasHrSetting')->where('accountBookId', $actor->companyId)
                ->whereIn('key', ['leave-approval', 'leave-policies', 'leave-general'])->orderBy('key')->get(['key', 'data'])->all()));
            if ($name === 'leave.decide.v1' && $row) {
                $employee = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('id', $row->employeeId)->first();
                $revision['employee_hash'] = hash('sha256', json_encode((array) $employee));
                if (isset($row->attachmentData)) {
                    $row->attachmentData = hash('sha256', is_resource($row->attachmentData) ? stream_get_contents($row->attachmentData) : $row->attachmentData);
                }
            }
        }

        return ['action' => $name, 'target_id' => $row->id ?? null, 'target_hash' => $row ? hash('sha256', json_encode((array) $row)) : null, ...$revision];
    }

    /** @return array<string, mixed> */
    public function execute(string $name, AssistantActor $actor, array $arguments, string $idempotencyKey): array
    {
        if ($name === 'travel.workflow.prepare.v1') {
            return $this->travelWorkflows->execute($actor, $arguments);
        }
        if (str_starts_with($name, 'package.')) {
            return $this->travelPackages->execute($name, $actor, $arguments);
        }
        if (in_array($name, ['travel.enquiry.save.v1', 'travel.traveller.save.v1'], true)) {
            return $this->travelContacts->execute($name, $actor, $arguments);
        }
        if (in_array($name, ['payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
            return $this->payroll->execute($name, $actor, $arguments);
        }
        if (str_starts_with($name, 'claim.')) {
            return $this->claims->execute($name, $actor, $arguments);
        }

        return match ($name) {
            'booking.create_quote.v1' => $this->executeQuote($actor, $arguments),
            'booking.update_quote.v1' => $this->executeQuoteUpdate($actor, $arguments),
            'booking.confirm.v1' => $this->confirmation->confirm($actor->companyId, $actor->user->id, $actor->role, $arguments['bookingId']),
            'booking.share_quote_whatsapp.v1' => $this->executeShareQuote($actor, $arguments),
            'payment.record_receipt.v1' => $this->executeReceipt($actor, $arguments, $idempotencyKey),
            'payment.allocate_deposit.v1' => $this->depositAllocations->allocate($actor->companyId, $actor->user->id,
                $arguments['depositId'], $arguments['bookingId'], (string) $arguments['amount']),
            'leave.apply.v1' => $this->executeLeave($actor, $arguments),
            'leave.decide.v1' => $this->leave->decide($actor->companyId, $actor->user->id, $actor->role, $arguments['requestId'], $arguments['decision'], $arguments['reason'] ?? null),
            default => throw new \RuntimeException('Read-only actions cannot be executed as proposals.'),
        };
    }

    /** @return array<string, mixed> */
    public function read(string $name, AssistantActor $actor, array $arguments): array
    {
        if ($name === 'travel.workflow.read.v1') {
            return $this->travelWorkflows->read($actor, $arguments);
        }
        if ($name === 'payroll.list.v1') {
            return $this->payroll->read($actor, $arguments);
        }

        return match ($name) {
            'booking.search.v1' => $this->searchBookings($actor, (string) ($arguments['query'] ?? '')),
            'booking.details.v1' => $this->bookingDetails($actor, (string) ($arguments['bookingReference'] ?? $arguments['query'] ?? '')),
            'payment.outstanding.v1' => $this->outstanding($actor, (string) ($arguments['query'] ?? '')),
            'leave.balance.v1' => $this->leave->balance($actor->companyId, $actor->user->id, $actor->role, $arguments['employeeName'] ?? null),
            'leave.pending.v1' => ['requests' => $this->leave->pending($actor->companyId, $actor->user->id, $actor->role)],
            'work.attention.v1' => $this->attention($actor, (string) ($arguments['scope'] ?? 'all')),
            'module.records.v1' => $this->moduleRecords(
                $actor,
                (string) ($arguments['module'] ?? ''),
                (string) ($arguments['resource'] ?? ''),
                (string) ($arguments['query'] ?? ''),
                (string) ($arguments['status'] ?? ''),
            ),
            'assistant.help.v1' => ['help' => 'Try: search MyAtlas records, prepare or update a travel package, prepare a booking quotation, show its outstanding balance, apply for leave, or show leave awaiting your review. Changes are prepared for review and require approval before they are saved.'],
            default => ['unsupported' => true, 'help' => 'I can help with bookings, booking payments and leave requests. Please restate the request using one of those workflows.'],
        };
    }

    private function validateQuote(AssistantActor $actor, array $arguments): array
    {
        if (empty($arguments['enquiryId']) && ! empty($arguments['enquiryReference'])) {
            $query = DB::table('TravelEnquiry')->where('accountBookId', $actor->companyId)->where('reference', trim((string) $arguments['enquiryReference']))
                ->when($actor->role === 'CLERK', fn ($builder) => $builder->where('assignedToUserId', $actor->user->id));
            $matches = $query->limit(2)->get(['id']);
            if ($matches->count() !== 1) {
                $arguments['_missing_fields'] = ['enquiryReference'];
                $arguments['_candidate_selections'] = $matches->map(fn (object $row): array => ['enquiryId' => $row->id])->all();

                return $arguments;
            }
            $arguments['enquiryId'] = $matches->first()->id;
        }
        if (! empty($arguments['enquiryId'])) {
            $enquiry = DB::table('TravelEnquiry')->where('accountBookId', $actor->companyId)->where('id', $arguments['enquiryId'])
                ->when($actor->role === 'CLERK', fn ($query) => $query->where('assignedToUserId', $actor->user->id))->first();
            abort_unless($enquiry, 404);
            $arguments['customerName'] = trim((string) ($arguments['customerName'] ?? '')) ?: $enquiry->customerName;
            $arguments['customerEmail'] = trim((string) ($arguments['customerEmail'] ?? '')) ?: $enquiry->email;
            $arguments['customerPhone'] = trim((string) ($arguments['customerPhone'] ?? '')) ?: $enquiry->phone;
            $arguments['travelers'] = $arguments['travelers'] ?? (int) $enquiry->travelers;
            if (empty($arguments['departureDate']) && empty($arguments['departureId']) && $enquiry->requestedTravelDate) {
                $arguments['departureDate'] = Carbon::parse($enquiry->requestedTravelDate)->toDateString();
            }
        }
        $missing = [];
        $customerName = trim((string) ($arguments['customerName'] ?? ''));
        if ($customerName === '') {
            $missing[] = 'customerName';
        }
        $packageName = trim((string) ($arguments['packageName'] ?? ''));
        $package = null;
        if ($packageName !== '') {
            $matches = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('active', true)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($packageName)])->limit(2)->get();
            if ($matches->count() === 1) {
                $package = $matches->first();
            } elseif ($matches->isEmpty()) {
                $candidates = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('active', true)
                    ->where(fn ($query) => $query->where('name', 'like', '%'.$packageName.'%')->orWhere('destination', 'like', '%'.$packageName.'%'))
                    ->limit(5)->get(['name', 'destination'])->map(fn ($row) => ['package' => $row->name, 'destination' => $row->destination])->all();
                $missing[] = 'packageName';
                $arguments['_candidate_selections'] = $candidates;
            } else {
                $missing[] = 'packageName';
            }
        } else {
            $missing[] = 'packageName';
        }
        if (! isset($arguments['travelers']) || filter_var($arguments['travelers'], FILTER_VALIDATE_INT) === false || (int) $arguments['travelers'] < 1 || (int) $arguments['travelers'] > 50) {
            $missing[] = 'travelers';
        }
        $arguments['_missing_fields'] = array_values(array_unique($missing));
        if ($package) {
            $arguments['packageId'] = $package->id;
            $arguments['packageName'] = $package->name;
        }
        if (! $missing) {
            $arguments = $this->quotations->validate([
                'customerName' => $customerName, 'customerEmail' => $arguments['customerEmail'] ?? null, 'customerPhone' => $arguments['customerPhone'] ?? null,
                'packageId' => $package->id, 'departureDate' => $arguments['departureDate'] ?? null, 'departureId' => $arguments['departureId'] ?? null,
                'travelers' => (int) $arguments['travelers'], 'sellUnitPrice' => $arguments['sellUnitPrice'] ?? null,
                'extraItems' => $arguments['extraItems'] ?? [], 'enquiryId' => $arguments['enquiryId'] ?? null,
            ]);
            $arguments['packageName'] = $package->name;
        }

        return $arguments;
    }

    private function validateConfirm(AssistantActor $actor, array $arguments): array
    {
        $reference = trim((string) ($arguments['bookingReference'] ?? ''));
        if ($reference === '') {
            $arguments['_missing_fields'] = ['bookingReference'];

            return $arguments;
        }
        $query = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('reference', $reference)
            ->when($actor->role === 'CLERK', fn ($builder) => $builder->where('salesUserId', $actor->user->id));
        $rows = $query->limit(2)->get(['id', 'status', 'reference']);
        if ($rows->count() !== 1) {
            $arguments['_missing_fields'] = ['bookingReference'];
            $arguments['_candidate_selections'] = $rows->map(fn ($row) => ['reference' => $row->reference, 'status' => $row->status])->all();

            return $arguments;
        }
        $booking = $rows->first();
        $arguments['bookingId'] = $booking->id;
        if ($booking->status !== 'QUOTED') {
            throw ValidationException::withMessages(['bookingReference' => 'Only an open quotation can be confirmed.']);
        }
        $latest = DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)->orderByDesc('version')->value('status');
        if ($latest && $latest !== 'ACCEPTED') {
            throw ValidationException::withMessages(['bookingReference' => 'The latest customer quotation must be accepted first.']);
        }

        return $arguments;
    }

    private function validateQuoteUpdate(AssistantActor $actor, array $arguments): array
    {
        $reference = trim((string) ($arguments['bookingReference'] ?? ''));
        $bookingId = trim((string) ($arguments['bookingId'] ?? ''));
        $query = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)
            ->when($bookingId !== '', fn ($builder) => $builder->where('id', $bookingId))
            ->when($bookingId === '' && $reference !== '', fn ($builder) => $builder->where('reference', $reference))
            ->when($actor->role === 'CLERK', fn ($builder) => $builder->where('salesUserId', $actor->user->id));
        $matches = $query->limit(2)->get();
        if ($matches->count() !== 1) {
            $arguments['_missing_fields'] = ['bookingReference'];
            $arguments['_candidate_selections'] = $matches->map(fn (object $booking): array => [
                'bookingId' => $booking->id, 'bookingReference' => $booking->reference,
            ])->all();

            return $arguments;
        }
        $booking = $matches->first();
        if ($booking->status !== 'QUOTED' || $booking->financeInvoiceId
            || DB::table('TravelBookingPayment')->where('bookingId', $booking->id)->exists()) {
            throw ValidationException::withMessages(['bookingReference' => 'Only an open quotation without an invoice or receipt can be amended.']);
        }

        $changes = $arguments;
        $provided = array_intersect(array_keys($changes), [
            'customerName', 'customerEmail', 'customerPhone', 'packageName', 'packageId', 'departureDate', 'departureId',
            'travelers', 'sellUnitPrice', 'extraItems', 'enquiryId',
        ]);
        if ($provided === []) {
            throw ValidationException::withMessages(['bookingReference' => 'Tell me what you want to change on this quotation.']);
        }

        $customer = DB::table('TravelCustomer')->where('accountBookId', $actor->companyId)->where('id', $booking->customerId)->first();
        $package = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $booking->packageId)->where('active', true)->first();
        abort_unless($customer && $package, 422, 'The current customer or package is no longer available.');
        $arguments = [
            ...$arguments,
            'bookingId' => $booking->id,
            'bookingReference' => $booking->reference,
            'customerName' => $arguments['customerName'] ?? $customer->name,
            'customerEmail' => $arguments['customerEmail'] ?? $customer->email,
            'customerPhone' => $arguments['customerPhone'] ?? $customer->phone,
            'packageId' => $arguments['packageId'] ?? $package->id,
            'packageName' => $arguments['packageName'] ?? $package->name,
            'travelers' => $arguments['travelers'] ?? (int) $booking->travelers,
            'sellUnitPrice' => $arguments['sellUnitPrice'] ?? max(0, (float) $booking->listUnitPrice - (float) $booking->discountPerTraveler),
            'extraItems' => $arguments['extraItems'] ?? (json_decode((string) $booking->extraItems, true) ?: []),
            'enquiryId' => $arguments['enquiryId'] ?? $booking->enquiryId,
        ];
        $departureId = $changes['departureId'] ?? $booking->departureId;
        $departureDate = $changes['departureDate'] ?? $booking->requestedDepartureDate;
        if (! empty($changes['departureId'])) {
            $departureDate = null;
        } elseif (! empty($changes['departureDate'])) {
            $departureId = null;
        }
        $arguments['departureId'] = $departureId;
        $arguments['departureDate'] = $departureDate;

        $validated = $this->validateQuote($actor, $arguments);
        $validated['bookingId'] = $booking->id;
        $validated['bookingReference'] = $booking->reference;
        $latestRevision = DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)->orderByDesc('version')->first(['status']);
        if ($latestRevision?->status === 'ACCEPTED') {
            $validated['_warnings'] = ['This amendment supersedes the accepted quotation. The customer must review and accept the revised quotation before the booking can be confirmed.'];
        }

        return $validated;
    }

    private function validateShareQuote(AssistantActor $actor, array $arguments): array
    {
        $reference = trim((string) ($arguments['bookingReference'] ?? ''));
        if ($reference === '') {
            $arguments['_missing_fields'] = ['bookingReference'];

            return $arguments;
        }
        $query = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('reference', $reference)
            ->when($actor->role === 'CLERK', fn ($builder) => $builder->where('salesUserId', $actor->user->id));
        $rows = $query->limit(2)->get(['id', 'status', 'reference', 'customerId']);
        if ($rows->count() !== 1 || $rows->first()->status !== 'QUOTED') {
            $arguments['_missing_fields'] = ['bookingReference'];
            $arguments['_candidate_selections'] = $rows->map(fn ($row) => ['reference' => $row->reference, 'status' => $row->status])->all();

            return $arguments;
        }
        $booking = $rows->first();
        $customer = DB::table('TravelCustomer')->where('accountBookId', $actor->companyId)->where('id', $booking->customerId)->first(['phone', 'email']);
        $channel = $arguments['channel'] ?? 'whatsapp';
        if (! in_array($channel, ['email', 'whatsapp', 'both'], true)) {
            throw ValidationException::withMessages(['channel' => 'Choose email, WhatsApp, or both.']);
        }
        $arguments['channel'] = $channel;
        $missing = [];
        if (in_array($channel, ['email', 'both'], true) && ! filter_var(trim((string) ($arguments['customerEmail'] ?? $customer?->email ?? '')), FILTER_VALIDATE_EMAIL)) {
            $missing[] = 'customerEmail';
        }
        if (in_array($channel, ['whatsapp', 'both'], true)) {
            $phone = preg_replace('/\D+/', '', (string) ($arguments['customerPhone'] ?? $customer?->phone ?? '')) ?? '';
            if (str_starts_with($phone, '00')) {
                $phone = substr($phone, 2);
            } elseif (str_starts_with($phone, '0')) {
                $phone = '60'.substr($phone, 1);
            }
            if (preg_match('/^\d{8,15}$/D', $phone) !== 1) {
                $missing[] = 'customerPhone';
            }
            $arguments['customerPhone'] = $arguments['customerPhone'] ?? $customer?->phone;
        }
        if ($missing !== []) {
            $arguments['_missing_fields'] = $missing;

            return $arguments;
        }
        if (isset($arguments['customerEmail'])) {
            $arguments['customerEmail'] = trim($arguments['customerEmail']);
        }
        if (isset($arguments['customerPhone'])) {
            $arguments['customerPhone'] = trim($arguments['customerPhone']);
        }
        if (isset($arguments['customerEmail']) && ! filter_var(trim($arguments['customerEmail']), FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['customerEmail' => 'Enter a valid customer email address.']);
        }
        $arguments['bookingId'] = $booking->id;
        $arguments['bookingReference'] = $booking->reference;
        $arguments['_missing_fields'] = [];

        return $arguments;
    }

    private function validateReceipt(AssistantActor $actor, array $arguments, ?string $messageId): array
    {
        $reference = trim((string) ($arguments['bookingReference'] ?? ''));
        $missing = [];
        if ($reference === '') {
            $missing[] = 'bookingReference';
        }
        $booking = $reference === '' ? null : DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('reference', $reference)
            ->when($actor->role === 'CLERK', fn ($query) => $query->where('salesUserId', $actor->user->id))->first();
        if (! $booking) {
            $missing[] = 'bookingReference';
        } elseif ($booking->status !== 'CONFIRMED' || ! $booking->financeInvoiceId) {
            throw ValidationException::withMessages(['bookingReference' => 'A confirmed booking with a Finance invoice is required.']);
        }
        if (! isset($arguments['amount']) || ! is_numeric($arguments['amount']) || (float) $arguments['amount'] <= 0
            || preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $arguments['amount']) !== 1) {
            $missing[] = 'amount';
        }
        $date = $arguments['date'] ?? null;
        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || ! Carbon::canBeCreatedFromFormat($date, 'Y-m-d')) {
            $date = now('Asia/Kuala_Lumpur')->toDateString();
        }
        $arguments['date'] = $date;
        if (! in_array($arguments['method'] ?? null, ['CASH', 'BANK', 'CHEQUE', 'CARD', 'EFT', 'OTHER'], true)) {
            $missing[] = 'method';
        }
        $attachment = $this->messageAttachment($actor, $messageId, $arguments['attachmentId'] ?? null);
        if (! $attachment || ! in_array($attachment->mime_type, ['application/pdf', 'image/png', 'image/jpeg'], true)) {
            $missing[] = 'payment proof (PDF, PNG or JPG)';
        } else {
            $arguments['attachmentId'] = $attachment->id;
        }
        if ($booking && is_numeric($arguments['amount'] ?? null)) {
            $invoice = DB::table('CustomerInvoice')->where('accountBookId', $actor->companyId)->where('id', $booking->financeInvoiceId)->first();
            if (! $invoice) {
                throw ValidationException::withMessages(['bookingReference' => 'The Finance invoice could not be found.']);
            }
            if (GeneralLedgerService::toCents((string) $arguments['amount']) > GeneralLedgerService::toCents((string) $invoice->balance)) {
                throw ValidationException::withMessages(['amount' => 'Receipt amount exceeds the current invoice balance.']);
            }
            $arguments['bookingId'] = $booking->id;
            $arguments['invoiceId'] = $invoice->id;
            $arguments['customerId'] = $invoice->customerId;
        }
        $arguments['_missing_fields'] = array_values(array_unique($missing));

        return $arguments;
    }

    private function validateDepositAllocation(AssistantActor $actor, array $arguments): array
    {
        $data = validator($arguments, [
            'depositId' => ['nullable', 'uuid'], 'depositNumber' => ['nullable', 'string', 'max:80'],
            'bookingId' => ['nullable', 'uuid'], 'bookingReference' => ['nullable', 'string', 'max:80'],
            'amount' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2'],
        ])->validate();
        $missing = [];
        $depositQuery = DB::table('TravelUnallocatedDeposit')->where('accountBookId', $actor->companyId)
            ->when(! empty($data['depositId']), fn ($q) => $q->where('id', $data['depositId']))
            ->when(empty($data['depositId']) && ! empty($data['depositNumber']), fn ($q) => $q->where('paymentNumber', $data['depositNumber']));
        $deposits = ! empty($data['depositId']) || ! empty($data['depositNumber']) ? $depositQuery->limit(2)->get() : collect();
        if ($deposits->count() !== 1) {
            $missing[] = 'depositNumber';
        } else {
            $data['depositId'] = $deposits->first()->id;
        }
        $bookingQuery = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)
            ->where('status', 'CONFIRMED')->whereNotNull('financeInvoiceId')
            ->when(! empty($data['bookingId']), fn ($q) => $q->where('id', $data['bookingId']))
            ->when(empty($data['bookingId']) && ! empty($data['bookingReference']), fn ($q) => $q->where('reference', trim($data['bookingReference'])));
        $bookings = ! empty($data['bookingId']) || ! empty($data['bookingReference']) ? $bookingQuery->limit(2)->get() : collect();
        if ($bookings->count() !== 1) {
            $missing[] = 'bookingReference';
        } else {
            $data['bookingId'] = $bookings->first()->id;
        }
        if (! isset($data['amount']) || ! is_numeric($data['amount']) || (float) $data['amount'] <= 0) {
            $missing[] = 'amount';
        }

        if ($deposits->count() === 1 && $bookings->count() === 1) {
            $deposit = $deposits->first();
            $booking = $bookings->first();
            if ($deposit->customerId !== $booking->customerId) {
                throw ValidationException::withMessages(['bookingReference' => 'Deposit and confirmed booking must belong to the same traveller.']);
            }
            if (DB::table('TravelDepositAllocation')->where('depositId', $deposit->id)->where('bookingId', $booking->id)->exists()) {
                throw ValidationException::withMessages(['bookingReference' => 'This deposit has already been applied to that booking.']);
            }
            if (isset($data['amount']) && is_numeric($data['amount'])) {
                $payment = DB::table('CustomerPayment')->where('accountBookId', $actor->companyId)->where('id', $deposit->financePaymentId)->first();
                $invoice = DB::table('CustomerInvoice')->where('accountBookId', $actor->companyId)->where('id', $booking->financeInvoiceId)->first();
                abort_unless($payment && $invoice, 404);
                $remaining = GeneralLedgerService::toCents((string) $payment->amount) - GeneralLedgerService::toCents((string) DB::table('CustomerPaymentApplication')->where('paymentId', $payment->id)->sum('amount'));
                $amountCents = GeneralLedgerService::toCents((string) $data['amount']);
                if ($amountCents > $remaining) {
                    throw ValidationException::withMessages(['amount' => 'The allocation exceeds the remaining deposit credit.']);
                }
                if ($amountCents > GeneralLedgerService::toCents((string) $invoice->balance)) {
                    throw ValidationException::withMessages(['amount' => 'The allocation exceeds the invoice balance.']);
                }
            }
            $data['bookingReference'] = $booking->reference;
        }
        $data['_missing_fields'] = array_values(array_unique($missing));

        return $data;
    }

    private function validateLeave(AssistantActor $actor, array $arguments, ?string $messageId): array
    {
        $arguments = validator($arguments, [
            'employeeId' => ['nullable', 'uuid'], 'employeeName' => ['nullable', 'string', 'max:200'],
            'leaveType' => ['nullable', 'string', 'max:100'], 'startDate' => ['nullable', 'date_format:Y-m-d'],
            'endDate' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['nullable', 'string', 'max:5000'],
            'attachmentId' => ['nullable', 'uuid'], 'halfDay' => ['nullable', 'boolean'],
        ])->validate();
        $source = $messageId ? (string) DB::table('atlas_ai_messages')->where('id', $messageId)->value('content') : '';
        if (($arguments['halfDay'] ?? false) || preg_match('/\b(half[- ]day|separuh hari|setengah hari)\b/iu', $source)) {
            throw ValidationException::withMessages(['leaveType' => 'Half-day leave is not supported by the current leave workflow.']);
        }
        unset($arguments['halfDay']);
        $missing = [];
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('employmentStatus', 'ACTIVE');
        $name = trim($arguments['employeeName'] ?? '');
        if (! empty($arguments['employeeId'])) {
            $employees->where('id', $arguments['employeeId']);
        } elseif ($name === '' || in_array(mb_strtolower($name), ['me', 'myself', 'saya', 'diri saya'], true)) {
            $employees->where('userId', $actor->user->id);
        } else {
            foreach (preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $employees->whereRaw('LOWER("fullName") LIKE ?', ['%'.addcslashes(mb_strtolower($word), '%_\\').'%']);
            }
        }
        if (! in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)) {
            $employees->where('userId', $actor->user->id);
        }
        $matches = $employees->orderBy('fullName')->limit(10)->get(['id', 'fullName', 'employeeNo']);
        $employee = $matches->count() === 1 ? $matches->first() : null;
        if (! $employee) {
            unset($arguments['employeeId']);
            $missing[] = 'employeeName';
            $arguments['_candidate_selections'] = $matches->map(fn ($row): array => ['employeeId' => $row->id, 'employeeName' => $row->fullName, 'employeeNo' => $row->employeeNo])->all();
        } else {
            $arguments['employeeId'] = $employee->id;
            $arguments['employeeName'] = $employee->fullName;
        }
        foreach (['leaveType', 'startDate', 'endDate'] as $field) {
            if (! is_string($arguments[$field] ?? null) || trim($arguments[$field]) === '') {
                $missing[] = $field;
            }
        }
        if (isset($arguments['startDate'], $arguments['endDate'])
            && Carbon::canBeCreatedFromFormat((string) $arguments['startDate'], 'Y-m-d')
            && Carbon::canBeCreatedFromFormat((string) $arguments['endDate'], 'Y-m-d')) {
            if ($arguments['endDate'] < $arguments['startDate']) {
                throw ValidationException::withMessages(['endDate' => 'The end date must be on or after the start date.']);
            }
            if ($arguments['startDate'] < now('Asia/Kuala_Lumpur')->toDateString()) {
                throw ValidationException::withMessages(['startDate' => 'Backdated leave policy is not configured for chat. Please use the HR form or check the policy with HR.']);
            }
            if (Carbon::parse($arguments['startDate'])->diffInDays(Carbon::parse($arguments['endDate'])) >= 366) {
                throw ValidationException::withMessages(['endDate' => 'A leave request cannot exceed one year.']);
            }
            if ($this->leave->workingDays($arguments['startDate'], $arguments['endDate']) === 0) {
                throw ValidationException::withMessages(['startDate' => 'Choose a period containing at least one working day.']);
            }
        }
        $attachment = $this->messageAttachment($actor, $messageId, $arguments['attachmentId'] ?? null);
        if (! empty($arguments['attachmentId']) && (! $attachment || ! Storage::disk($attachment->disk)->exists($attachment->storage_path))) {
            throw ValidationException::withMessages(['attachmentId' => 'Choose an available attachment uploaded in this chat.']);
        }
        if ($attachment && (! in_array($attachment->mime_type, ['application/pdf', 'image/png', 'image/jpeg'], true) || $attachment->size_bytes > 3 * 1024 * 1024)) {
            throw ValidationException::withMessages(['attachment' => 'Leave attachments must be PDF, PNG or JPG and no larger than 3 MB.']);
        }
        if ($attachment) {
            $arguments['attachmentId'] = $attachment->id;
        }
        $approval = DB::table('AtlasHrSetting')->where('accountBookId', $actor->companyId)->where('key', 'leave-approval')->value('data');
        $approval = is_string($approval) ? json_decode($approval, true) : $approval;
        if (($approval['requireReason'] ?? false) && ! trim((string) ($arguments['reason'] ?? ''))) {
            $missing[] = 'reason';
        }
        $policies = DB::table('AtlasHrSetting')->where('accountBookId', $actor->companyId)->where('key', 'leave-policies')->value('data');
        $policies = is_string($policies) ? json_decode($policies, true) : $policies;
        $normalizeType = static function (string $value): string {
            $value = trim(preg_replace('/\b(leave|cuti)\b/iu', '', mb_strtolower($value)) ?? '');

            return match ($value) {
                'sakit' => 'sick', 'tahunan' => 'annual', 'kecemasan' => 'emergency', default => $value
            };
        };
        $policy = collect($policies['policies'] ?? [])->first(fn ($item) => ($item['enabled'] ?? true) !== false
            && $normalizeType((string) ($item['name'] ?? '')) === $normalizeType((string) ($arguments['leaveType'] ?? '')));
        if ($policy) {
            $arguments['leaveType'] = $policy['name'];
        } else {
            $missing[] = 'leaveType';
            $arguments['_warnings'] = ['Choose an enabled leave type configured by HR.'];
        }
        if (($policy['attachmentRequired'] ?? false) && ! $attachment) {
            $missing[] = 'attachment';
        }
        if ($missing === []) {
            $this->leave->validateApplication($actor->companyId, $actor->user->id, $actor->role, [
                'employeeId' => $arguments['employeeId'], 'leaveType' => $arguments['leaveType'],
                'startDate' => $arguments['startDate'], 'endDate' => $arguments['endDate'], 'reason' => $arguments['reason'] ?? null,
            ], $attachment !== null);
        }
        $arguments['_missing_fields'] = array_values(array_unique($missing));

        return $arguments;
    }

    private function validateLeaveDecision(AssistantActor $actor, array $arguments): array
    {
        $arguments = validator($arguments, [
            'requestId' => ['nullable', 'uuid'], 'employeeName' => ['nullable', 'string', 'max:200'],
            'leaveType' => ['nullable', 'string', 'max:100'], 'startDate' => ['nullable', 'date_format:Y-m-d'],
            'decision' => ['nullable', 'string', 'in:APPROVED,REJECTED'], 'reason' => ['nullable', 'string', 'max:5000'],
        ])->validate();
        $decision = strtoupper((string) ($arguments['decision'] ?? ''));
        if (! in_array($decision, ['APPROVED', 'REJECTED'], true)) {
            $arguments['_missing_fields'] = ['decision'];

            return $arguments;
        }
        if (empty($arguments['requestId']) && empty($arguments['employeeName']) && empty($arguments['leaveType']) && empty($arguments['startDate'])) {
            $arguments['_missing_fields'] = ['requestId'];

            return $arguments;
        }
        $query = DB::table('AtlasHrLeaveRequest as leave')->join('AtlasEmployee as employee', function ($join): void {
            $join->on('employee.id', '=', 'leave.employeeId')->on('employee.accountBookId', '=', 'leave.accountBookId');
        })
            ->where('leave.accountBookId', $actor->companyId)->where('employee.accountBookId', $actor->companyId)
            ->where('leave.status', 'PENDING')->where(fn ($query) => $query->whereNull('employee.userId')->orWhere('employee.userId', '<>', $actor->user->id));
        if (! empty($arguments['requestId'])) {
            $query->where('leave.id', $arguments['requestId']);
        } else {
            if (! empty($arguments['employeeName'])) {
                foreach (preg_split('/\s+/u', trim($arguments['employeeName']), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    $query->whereRaw('LOWER(employee."fullName") LIKE ?', ['%'.addcslashes(mb_strtolower($word), '%_\\').'%']);
                }
            }
            if (! empty($arguments['leaveType'])) {
                $query->whereRaw('LOWER(leave."leaveType") = ?', [mb_strtolower(trim($arguments['leaveType']))]);
            }
            if (! empty($arguments['startDate'])) {
                $query->whereDate('leave.startDate', $arguments['startDate']);
            }
        }
        $rows = $query->limit(20)->get(['leave.id', 'leave.leaveType', 'leave.startDate', 'leave.endDate', 'leave.status', 'employee.fullName', 'employee.userId', 'employee.managerUserId']);
        $authorized = $rows->filter(function ($row) use ($actor): bool {
            try {
                $this->leave->validateDecision($actor->companyId, $actor->user->id, $actor->role, $row->id, 'REJECTED', 'Authorization check');

                return true;
            } catch (HttpException|ValidationException) {
                return false;
            }
        });
        if ($authorized->count() !== 1) {
            $arguments['_candidate_selections'] = $authorized->map(fn ($row) => [
                'requestId' => $row->id, 'employeeName' => $row->fullName, 'leaveType' => $row->leaveType, 'startDate' => $row->startDate, 'endDate' => $row->endDate,
            ])->all();
            $arguments['_missing_fields'] = ['leave request'];

            return $arguments;
        }
        $arguments['requestId'] = $authorized->first()->id;
        $arguments['decision'] = $decision;
        $settings = DB::table('AtlasHrSetting')->where('accountBookId', $actor->companyId)->where('key', 'leave-approval')->value('data');
        $settings = is_string($settings) ? json_decode($settings, true) : $settings;
        if (($decision === 'REJECTED' || ($settings['requireReason'] ?? false)) && ! trim($arguments['reason'] ?? '')) {
            $arguments['_missing_fields'] = ['reason'];

            return $arguments;
        }
        $this->leave->validateDecision($actor->companyId, $actor->user->id, $actor->role, $arguments['requestId'], $decision, $arguments['reason'] ?? null);

        return $arguments;
    }

    private function quotePreview(AssistantActor $actor, array $arguments): array
    {
        if (($arguments['_missing_fields'] ?? []) !== []) {
            return ['title' => 'Quotation details needed', 'summary' => 'Complete the highlighted fields before this quotation can be reviewed.'];
        }
        $package = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $arguments['packageId'])->first();
        $unit = (int) round((float) ($arguments['sellUnitPrice'] ?? $package->promoPrice ?? $package->listPrice) * 100);
        $travelers = (int) $arguments['travelers'];
        $extras = collect($arguments['extraItems'] ?? [])->sum(fn ($item) => (int) round((float) $item['quantity'] * (float) $item['unitPrice'] * (! empty($item['perTraveler']) ? $travelers : 1) * 100));

        return ['title' => 'Create booking quotation', 'summary' => "Prepare a quote for {$arguments['customerName']} for {$package->name}.",
            'customer' => ['name' => $arguments['customerName'], 'email' => $arguments['customerEmail'] ?? null, 'phone' => $arguments['customerPhone'] ?? null],
            'package' => ['name' => $package->name, 'departure_date' => $arguments['departureDate'] ?? null],
            'travelers' => $travelers, 'unit_price_myr' => number_format($unit / 100, 2, '.', ''),
            'extras_myr' => number_format($extras / 100, 2, '.', ''), 'total_myr' => number_format(($unit * $travelers + $extras) / 100, 2, '.', ''),
            'side_effects' => ['Save a QUOTED booking, match or create the travel customer, update linked enquiry when present.'],
            'warnings' => ['Customer acceptance and booking confirmation are separate steps; no Finance invoice is created by this quotation.']];
    }

    private function quoteUpdatePreview(AssistantActor $actor, array $arguments): array
    {
        $preview = $this->quotePreview($actor, $arguments);
        $preview['title'] = 'Amend quotation '.($arguments['bookingReference'] ?? '');
        $preview['summary'] = 'Review the requested changes to quotation '.($arguments['bookingReference'] ?? '').' before saving a new revision.';
        $preview['side_effects'] = ['Save the revised quote using the existing quotation service. Any previously sent or accepted revision is superseded; the customer must accept the new revision before booking confirmation.'];
        $preview['warnings'] = ['This is available only while the booking remains an open quotation with no invoice or receipt. Customer acceptance and signing requirements continue to apply.'];

        return $preview;
    }

    private function confirmPreview(AssistantActor $actor, array $arguments): array
    {
        if (($arguments['_missing_fields'] ?? []) !== []) {
            return ['title' => 'Booking selection needed', 'summary' => 'Choose one authorized open quotation before continuing.'];
        }
        $row = DB::table('TravelBooking as booking')->join('TravelCustomer as customer', function ($join): void {
            $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
        })
            ->join('TravelPackage as package', function ($join): void {
                $join->on('package.id', '=', 'booking.packageId')->on('package.accountBookId', '=', 'booking.accountBookId');
            })->where('booking.accountBookId', $actor->companyId)
            ->where('booking.id', $arguments['bookingId'])->first(['booking.reference', 'booking.status', 'booking.total', 'booking.travelers', 'booking.requestedDepartureDate', 'customer.name', 'package.name as package']);

        return ['title' => 'Confirm booking '.$row->reference, 'summary' => "Confirm {$row->package} for {$row->name}.",
            'booking' => ['reference' => $row->reference, 'status' => $row->status, 'travelers' => $row->travelers, 'departure_date' => $row->requestedDepartureDate],
            'total_myr' => number_format((float) $row->total, 2),
            'side_effects' => ['Confirm booking, create or reuse the departure date, mark linked enquiry won, synchronize Finance invoice and commission.'],
            'warnings' => ['The latest customer quote must already be accepted; seats and invoice synchronization will be rechecked.']];
    }

    private function shareQuotePreview(AssistantActor $actor, array $arguments): array
    {
        if (($arguments['_missing_fields'] ?? []) !== []) {
            return ['title' => 'Quotation selection needed', 'summary' => 'Provide one open booking quotation reference to prepare its WhatsApp share link.'];
        }
        $row = DB::table('TravelBooking as booking')->join('TravelCustomer as customer', function ($join): void {
            $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
        })
            ->join('TravelPackage as package', function ($join): void {
                $join->on('package.id', '=', 'booking.packageId')->on('package.accountBookId', '=', 'booking.accountBookId');
            })->where('booking.accountBookId', $actor->companyId)
            ->where('booking.id', $arguments['bookingId'])->first(['booking.reference', 'booking.status', 'booking.total', 'customer.name', 'customer.phone', 'customer.email', 'package.name as package']);

        $channel = $arguments['channel'] ?? 'whatsapp';
        $recipient = in_array($channel, ['email', 'both'], true) ? ($arguments['customerEmail'] ?? $row->email) : $row->phone;

        return ['title' => 'Prepare quotation delivery for '.$row->reference, 'summary' => "Prepare the acceptance link for {$row->package} and deliver it to {$row->name} by {$channel}.",
            'booking' => $row->reference, 'customer' => $row->name, 'channel' => $channel, 'recipient' => $recipient,
            'total_myr' => number_format((float) $row->total, 2),
            'side_effects' => ['Create a fresh, seven-day acceptance-link revision.', ...($channel === 'whatsapp' || $channel === 'both' ? ['Open WhatsApp with the message filled in; a staff member must press Send.'] : []), ...($channel === 'email' || $channel === 'both' ? ['Send through the company mail configuration and record delivery only if the mail transport succeeds.'] : [])],
            'warnings' => $channel === 'whatsapp' || $channel === 'both' ? ['WhatsApp remains a staff hand-off; opening the chat does not mark the message as sent.'] : []];
    }

    private function receiptPreview(AssistantActor $actor, array $arguments): array
    {
        if (($arguments['_missing_fields'] ?? []) !== []) {
            return ['title' => 'Payment receipt details needed', 'summary' => 'Provide the confirmed booking, amount, method and attach the payment slip.'];
        }
        $row = DB::table('TravelBooking as booking')->join('TravelCustomer as customer', function ($join): void {
            $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
        })
            ->join('CustomerInvoice as invoice', function ($join): void {
                $join->on('invoice.id', '=', 'booking.financeInvoiceId')->on('invoice.accountBookId', '=', 'booking.accountBookId');
            })->where('booking.accountBookId', $actor->companyId)
            ->where('booking.id', $arguments['bookingId'])->first(['booking.reference', 'customer.name', 'invoice.number', 'invoice.balance']);
        $attachment = DB::table('atlas_ai_attachments')->where('id', $arguments['attachmentId'])->first(['original_name']);

        return ['title' => 'Record customer payment received', 'summary' => "Record payment for booking {$row->reference}.",
            'booking' => $row->reference, 'invoice' => $row->number, 'customer' => $row->name,
            'outstanding_myr' => number_format((float) $row->balance, 2), 'amount_myr' => number_format((float) $arguments['amount'], 2),
            'date' => $arguments['date'], 'method' => $arguments['method'], 'reference' => $arguments['reference'] ?? null, 'proof' => $attachment?->original_name,
            'side_effects' => ['Post a Finance customer receipt and balanced journal, apply it to the invoice, and record the Travel payment.'],
            'warnings' => ['This records a payment Atlas has already received. It does not initiate a bank transfer or charge a card.']];
    }

    private function depositAllocationPreview(AssistantActor $actor, array $arguments): array
    {
        if (($arguments['_missing_fields'] ?? []) !== []) {
            return ['title' => 'Deposit allocation details needed', 'summary' => 'Choose an unallocated deposit and a confirmed booking, then enter the amount to apply.'];
        }
        $deposit = DB::table('TravelUnallocatedDeposit')->where('accountBookId', $actor->companyId)->where('id', $arguments['depositId'])->first();
        $booking = DB::table('TravelBooking as booking')->join('TravelCustomer as customer', function ($join): void {
            $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
        })
            ->join('CustomerInvoice as invoice', function ($join): void {
                $join->on('invoice.id', '=', 'booking.financeInvoiceId')->on('invoice.accountBookId', '=', 'booking.accountBookId');
            })->where('booking.accountBookId', $actor->companyId)
            ->where('booking.id', $arguments['bookingId'])->first(['customer.name', 'invoice.number', 'invoice.balance']);

        return ['title' => 'Apply deposit to '.$arguments['bookingReference'],
            'summary' => 'Apply RM '.number_format((float) $arguments['amount'], 2).' from receipt '.$deposit->paymentNumber.' to invoice '.$booking->number.' for '.$booking->name.'.',
            'side_effects' => ['Use the existing Travel deposit allocation service, update the invoice balance and post the Finance journal entry.'],
            'warnings' => ['This moves an already received deposit credit; it does not create a new receipt.']];
    }

    private function leavePreview(AssistantActor $actor, array $arguments): array
    {
        if (($arguments['_missing_fields'] ?? []) !== []) {
            return ['title' => 'Leave application details needed', 'summary' => 'Complete the employee, leave type and dates before review.'];
        }
        $employee = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('id', $arguments['employeeId'])->first();
        $workingDays = $this->leave->workingDays($arguments['startDate'], $arguments['endDate']);
        $attachment = ! empty($arguments['attachmentId']) ? DB::table('atlas_ai_attachments')->where('account_book_id', $actor->companyId)
            ->where('id', $arguments['attachmentId'])->first(['original_name']) : null;

        return ['title' => 'Submit leave application', 'summary' => "Submit {$arguments['leaveType']} leave for {$employee->fullName}.",
            'employee' => $employee->fullName, 'leave_type' => $arguments['leaveType'], 'start_date' => $arguments['startDate'], 'end_date' => $arguments['endDate'],
            'working_days' => $workingDays,
            'reason' => $arguments['reason'] ?? null, 'attachment' => $attachment?->original_name,
            'side_effects' => ['Create a leave request under configured policy and approval steps.'],
            'warnings' => ['The leave request remains subject to the company approval workflow.']];
    }

    private function leaveDecisionPreview(AssistantActor $actor, array $arguments): array
    {
        if (($arguments['_missing_fields'] ?? []) !== []) {
            return ['title' => 'Leave decision details needed', 'summary' => 'Choose the request and provide any required review reason before confirmation.'];
        }
        $row = DB::table('AtlasHrLeaveRequest as leave')->join('AtlasEmployee as employee', function ($join): void {
            $join->on('employee.id', '=', 'leave.employeeId')->on('employee.accountBookId', '=', 'leave.accountBookId');
        })
            ->where('leave.accountBookId', $actor->companyId)->where('employee.accountBookId', $actor->companyId)->where('leave.id', $arguments['requestId'])
            ->first(['leave.leaveType', 'leave.startDate', 'leave.endDate', 'leave.reason', 'leave.approvalStep', 'leave.attachmentName', 'employee.fullName', 'employee.userId']);

        $verb = $arguments['decision'] === 'APPROVED' ? 'Approve' : 'Reject';
        $administrativeApproval = $arguments['decision'] === 'APPROVED' && in_array($actor->role, ['OWNER', 'ADMIN'], true);

        return ['title' => $verb.' leave request', 'summary' => "{$verb} {$row->leaveType} leave for {$row->fullName}.".($administrativeApproval ? ' Admin approval will complete the remaining approval steps.' : ''),
            'employee' => $row->fullName, 'leave_type' => $row->leaveType, 'start_date' => $row->startDate, 'end_date' => $row->endDate,
            'working_days' => $this->leave->workingDays($row->startDate, $row->endDate),
            'reason' => $row->reason, 'review_reason' => $arguments['reason'] ?? null, 'attachment' => $row->attachmentName, 'approval_step' => $row->approvalStep,
            'side_effects' => [],
            'warnings' => ['Self-approval is prohibited; the current approval step and your authority will be checked again.']];
    }

    private function executeQuote(AssistantActor $actor, array $arguments): array
    {
        unset($arguments['_missing_fields'], $arguments['_candidate_selections'], $arguments['_warnings']);
        $data = $this->quotations->validate($arguments);
        $id = $this->quotations->create($actor->companyId, $actor->user->id, $actor->role, $data);
        $booking = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $id)->first(['reference', 'total']);

        return ['booking_id' => $id, 'reference' => $booking->reference, 'status' => 'QUOTED', 'total_myr' => (string) $booking->total,
            'url' => route('bookings.edit', ['id' => $id])];
    }

    private function executeQuoteUpdate(AssistantActor $actor, array $arguments): array
    {
        $bookingId = $arguments['bookingId'];
        unset($arguments['_missing_fields'], $arguments['_candidate_selections'], $arguments['_warnings'], $arguments['bookingId'], $arguments['bookingReference'], $arguments['packageName']);
        $data = $this->quotations->validate($arguments);
        $this->quotations->update($actor->companyId, $actor->user->id, $actor->role, $bookingId, $data);
        $booking = DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $bookingId)->first(['reference', 'total']);

        return ['booking_id' => $bookingId, 'reference' => $booking->reference, 'status' => 'QUOTED', 'total_myr' => (string) $booking->total,
            'url' => route('bookings.edit', ['id' => $bookingId])];
    }

    private function executeShareQuote(AssistantActor $actor, array $arguments): array
    {
        $channel = $arguments['channel'] ?? 'whatsapp';
        $contact = array_intersect_key($arguments, array_flip(['customerEmail', 'customerPhone']));
        $link = $this->quoteLinks->issue($actor->companyId, $actor->role, $actor->user->id, $arguments['bookingId'], $contact !== [] ? $contact : null);
        $result = [
            'booking_id' => $arguments['bookingId'], 'booking_reference' => $link['reference'],
            'quote_url' => $link['url'], 'quote_token' => $link['token'], 'status' => 'LINK_READY',
        ];
        if (in_array($channel, ['whatsapp', 'both'], true)) {
            $phone = preg_replace('/\D+/', '', (string) $link['phone']) ?? '';
            if (str_starts_with($phone, '00')) {
                $phone = substr($phone, 2);
            } elseif (str_starts_with($phone, '0')) {
                $phone = '60'.substr($phone, 1);
            }
            abort_unless(preg_match('/^\d{8,15}$/D', $phone) === 1, 422, 'The customer WhatsApp number is not valid. Update it in the Travel customer record.');
            $message = "Hello {$link['customer']}, your quotation {$link['reference']} is ready. Please review and respond here:\n\n{$link['url']}";
            $result['whatsapp_url'] = 'https://wa.me/'.$phone.'?text='.rawurlencode($message);
            $result['whatsapp_status'] = 'READY_FOR_STAFF_TO_SEND';
            $result['whatsapp_number'] = $link['phone'];
        }
        if (in_array($channel, ['email', 'both'], true)) {
            $email = trim((string) ($arguments['customerEmail'] ?? $link['email'] ?? ''));
            if (in_array(config('mail.default'), ['log', 'array'], true)) {
                throw new \RuntimeException('The company mail transport is not configured for delivery.');
            }
            $quote = DB::table('TravelQuoteRevision')->where('bookingId', $arguments['bookingId'])->where('tokenHash', hash('sha256', $link['token']))->first();
            abort_unless($quote, 404);
            $snapshot = json_decode($quote->snapshot, true) ?: [];
            $companyName = (string) ($snapshot['company']['name'] ?? DB::table('AccountBook')->where('id', $actor->companyId)->value('name') ?? 'Travel company');
            Mail::raw("Dear {$link['customer']},\n\nYour quotation {$link['reference']} from {$companyName} is ready. Review the quotation and respond securely here:\n{$link['url']}\n\nRegards,\n{$companyName}", function ($message) use ($email, $link, $companyName): void {
                $message->to($email)->subject("Travel quotation {$link['reference']} from {$companyName}");
            });
            $snapshot['delivery'] = ['channels' => ['email'], 'sentAt' => now()->toIso8601String()];
            DB::table('TravelQuoteRevision')->where('id', $quote->id)->where('status', 'LINK_READY')->update([
                'status' => 'SENT', 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
            $result['email_status'] = 'SENT';
            $result['email_recipient'] = $email;
            $result['status'] = 'SENT';
        }

        return $result;
    }

    private function executeReceipt(AssistantActor $actor, array $arguments, string $idempotencyKey): array
    {
        $attachment = DB::table('atlas_ai_attachments')->where('account_book_id', $actor->companyId)->where('id', $arguments['attachmentId'])->first();
        abort_unless($attachment && Storage::disk($attachment->disk)->exists($attachment->storage_path), 422);
        $extension = match ($attachment->mime_type) {
            'application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', default => null
        };
        abort_unless($extension, 422);
        $filename = (string) Str::uuid().'.'.$extension;
        $proofKey = 'laravel/'.$filename;
        $target = 'atlas-payment-proofs/'.$filename;
        abort_unless(Storage::disk('local')->put($target, Storage::disk($attachment->disk)->get($attachment->storage_path)), 500);
        try {
            $requestId = substr($idempotencyKey, 0, 8).'-'.substr($idempotencyKey, 8, 4).'-4'.substr($idempotencyKey, 13, 3).'-a'.substr($idempotencyKey, 17, 3).'-'.substr($idempotencyKey, 20, 12);
            $paymentId = $this->receipts->post($actor->companyId, $arguments['customerId'], [
                'requestId' => $requestId, 'date' => $arguments['date'], 'amount' => (string) $arguments['amount'],
                'method' => $arguments['method'], 'reference' => $arguments['reference'] ?? null, 'notes' => $arguments['notes'] ?? null,
            ], $proofKey, $attachment->original_name, $attachment->mime_type, $attachment->size_bytes,
                DB::table('TravelBooking')->where('accountBookId', $actor->companyId)->where('id', $arguments['bookingId'])->first(), createdById: $actor->user->id);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($target);
            throw $exception;
        }

        return ['payment_id' => $paymentId, 'booking_id' => $arguments['bookingId'], 'invoice_id' => $arguments['invoiceId'], 'status' => 'POSTED'];
    }

    private function executeLeave(AssistantActor $actor, array $arguments): array
    {
        $attachment = null;
        if (! empty($arguments['attachmentId'])) {
            $row = $this->messageAttachment($actor, null, $arguments['attachmentId']);
            if ($row && Storage::disk($row->disk)->exists($row->storage_path)) {
                $attachment = ['name' => $row->original_name, 'mime' => $row->mime_type, 'data' => Storage::disk($row->disk)->get($row->storage_path)];
            }
        }
        $id = $this->leave->submit($actor->companyId, $actor->user->id, $actor->role, [
            'employeeId' => $arguments['employeeId'], 'leaveType' => $arguments['leaveType'], 'startDate' => $arguments['startDate'],
            'endDate' => $arguments['endDate'], 'reason' => $arguments['reason'] ?? null,
        ], $attachment);

        $status = DB::table('AtlasHrLeaveRequest')->where('accountBookId', $actor->companyId)->where('id', $id)->value('status');

        return ['leave_request_id' => $id, 'status' => $status, 'url' => '/modules/hr/leave'];
    }

    private function searchBookings(AssistantActor $actor, string $term): array
    {
        $query = DB::table('TravelBooking as booking')->leftJoin('TravelCustomer as customer', function ($join): void {
            $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
        })
            ->leftJoin('TravelPackage as package', function ($join): void {
                $join->on('package.id', '=', 'booking.packageId')->on('package.accountBookId', '=', 'booking.accountBookId');
            })->where('booking.accountBookId', $actor->companyId)
            ->when($actor->role === 'CLERK', fn ($builder) => $builder->where('booking.salesUserId', $actor->user->id));
        if (trim($term) !== '') {
            $like = '%'.trim($term).'%';
            $query->where(fn ($builder) => $builder->where('booking.reference', 'like', $like)->orWhere('customer.name', 'like', $like)->orWhere('package.name', 'like', $like));
        }
        $rows = $query->orderByDesc('booking.createdAt')->limit(20)->get(['booking.id', 'booking.reference', 'booking.status', 'booking.total', 'booking.requestedDepartureDate', 'customer.name as customer', 'package.name as package']);

        return ['bookings' => $rows->map(fn ($row) => [...(array) $row, 'url' => route('bookings.edit', ['id' => $row->id], false)])->all()];
    }

    /** @return array<string, mixed> */
    private function attention(AssistantActor $actor, string $scope): array
    {
        $companyId = $actor->companyId;
        $sections = [];
        if (in_array($scope, ['all', 'travel_reminders'], true) && $actor->allowsPermission('travel.reminders.view')) {
            $sections['travel_reminders'] = DB::table('TravelReminder')->where('accountBookId', $companyId)->where('status', 'OPEN')
                ->when($actor->role === 'CLERK', fn ($query) => $query->where('assigneeId', $actor->user->id))
                ->orderBy('dueAt')->limit(25)->get(['title', 'detail', 'kind', 'dueAt', 'targetType', 'targetId'])
                ->map(fn (object $row): array => [
                    'item' => $row->title, 'details' => $row->detail, 'type' => $row->kind,
                    'dueDate' => $row->dueAt, 'open' => $this->reminderUrl($row->targetType, $row->targetId),
                ])->all();
        }
        if (in_array($scope, ['all', 'leave_requests'], true) && $actor->allowsPermission('hr.leave.view')) {
            $sections['leave_requests'] = $this->leave->pending($companyId, $actor->user->id, $actor->role);
        }
        if (in_array($scope, ['all', 'claims'], true) && $actor->allowsPermission('hr.claims.view')) {
            $sections['claims'] = DB::table('AtlasHrClaim as claim')->join('AtlasEmployee as employee', function ($join): void {
                $join->on('employee.id', '=', 'claim.employeeId')->on('employee.accountBookId', '=', 'claim.accountBookId');
            })
                ->where('claim.accountBookId', $companyId)->where('employee.accountBookId', $companyId)->where('claim.status', 'PENDING')
                ->when(in_array($actor->role, ['CLERK', 'VIEWER'], true), fn ($query) => $query->where(fn ($scope) => $scope->where('employee.userId', $actor->user->id)->orWhere('employee.managerUserId', $actor->user->id)))
                ->orderBy('claim.claimDate')->limit(25)->get(['claim.id', 'claim.claimDate', 'claim.category', 'claim.amount', 'claim.status', 'employee.fullName'])
                ->map(fn (object $row): array => [
                    'employee' => $row->fullName, 'date' => $row->claimDate, 'category' => $row->category,
                    'amount_myr' => number_format((float) $row->amount, 2), 'status' => $row->status,
                    'open' => route('resources.index', ['module' => 'hr', 'resource' => 'claims'], false),
                ])->all();
        }
        if (in_array($scope, ['all', 'unpaid_invoices'], true) && $actor->allowsPermission('finance.invoices.view')) {
            $sections['unpaid_invoices'] = DB::table('CustomerInvoice as invoice')->join('Customer as customer', function ($join): void {
                $join->on('customer.id', '=', 'invoice.customerId')->on('customer.accountBookId', '=', 'invoice.accountBookId');
            })
                ->where('invoice.accountBookId', $companyId)->where('customer.accountBookId', $companyId)
                ->whereNotIn('invoice.status', ['PAID', 'VOID'])
                ->orderBy('invoice.dueDate')->limit(25)->get(['invoice.id', 'invoice.number', 'invoice.dueDate', 'invoice.balance', 'invoice.currency', 'customer.name'])
                ->map(fn (object $row): array => [
                    'invoice' => $row->number, 'customer' => $row->name, 'dueDate' => $row->dueDate,
                    'balance' => $row->currency.' '.number_format((float) $row->balance, 2), 'status' => 'Outstanding',
                    'open' => route('finance.documents.show', ['kind' => 'invoices', 'id' => $row->id], false),
                ])->all();
        }
        if (in_array($scope, ['all', 'supplier_bills'], true) && $actor->allowsPermission('finance.supplier-bills.view')) {
            $sections['supplier_bills'] = DB::table('SupplierInvoice as invoice')->join('Supplier as supplier', function ($join): void {
                $join->on('supplier.id', '=', 'invoice.supplierId')->on('supplier.accountBookId', '=', 'invoice.accountBookId');
            })
                ->where('invoice.accountBookId', $companyId)->where('supplier.accountBookId', $companyId)
                ->where('invoice.status', '<>', 'VOID')->where('invoice.balance', '>', 0)
                ->orderBy('invoice.dueDate')->limit(25)->get(['invoice.id', 'invoice.number', 'invoice.dueDate', 'invoice.balance', 'invoice.currency', 'supplier.name'])
                ->map(fn (object $row): array => [
                    'bill' => $row->number, 'supplier' => $row->name, 'dueDate' => $row->dueDate,
                    'balance' => $row->currency.' '.number_format((float) $row->balance, 2), 'status' => 'Outstanding',
                    'open' => route('finance.documents.show', ['kind' => 'supplier-bills', 'id' => $row->id], false),
                ])->all();
        }
        if (in_array($scope, ['all', 'payroll'], true) && $actor->allowsPermission('hr.payroll.view')) {
            $sections['payroll'] = DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->where('status', 'DRAFT')
                ->orderByDesc('year')->orderByDesc('month')->limit(12)->get(['id', 'year', 'month', 'status', 'createdAt'])
                ->map(fn (object $row): array => [
                    'period' => sprintf('%04d-%02d', $row->year, $row->month), 'status' => $row->status,
                    'createdAt' => $row->createdAt, 'open' => route('payroll.index', ['run' => $row->id, 'year' => $row->year], false),
                ])->all();
        }
        if (in_array($scope, ['all', 'bank_reconciliation'], true) && $actor->allowsPermission('finance.banks.view')) {
            $sections['bank_reconciliation'] = DB::table('BankReconciliation as reconciliation')->join('BankAccount as bank', function ($join): void {
                $join->on('bank.id', '=', 'reconciliation.bankAccountId')->on('bank.accountBookId', '=', 'reconciliation.accountBookId');
            })
                ->where('reconciliation.accountBookId', $companyId)->where('bank.accountBookId', $companyId)->where('reconciliation.status', 'DRAFT')
                ->orderBy('reconciliation.statementDate')->limit(20)->get(['reconciliation.id', 'reconciliation.statementDate', 'reconciliation.statementBalance', 'bank.name as bankName', 'bank.id as bankId'])
                ->map(fn (object $row): array => [
                    'bank' => $row->bankName, 'statementDate' => $row->statementDate, 'statementBalance' => number_format((float) $row->statementBalance, 2),
                    'status' => 'DRAFT', 'open' => route('finance.banks.reconcile', ['id' => $row->bankId, 'reconciliation' => $row->id], false),
                ])->all();
        }
        if (in_array($scope, ['all', 'commissions'], true) && $actor->allowsPermission('travel.commissions.view')) {
            $sections['commissions'] = DB::table('TravelBooking as booking')->leftJoin('TravelCustomer as customer', function ($join): void {
                $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
            })
                ->where('booking.accountBookId', $companyId)->where('booking.commissionStatus', 'PENDING')->where('booking.status', '<>', 'CANCELLED')
                ->when($actor->role === 'CLERK', fn ($query) => $query->where('booking.salesUserId', $actor->user->id))
                ->orderByDesc('booking.createdAt')->limit(25)->get(['booking.id', 'booking.reference', 'booking.commissionAmount', 'customer.name as customer'])
                ->map(fn (object $row): array => [
                    'booking' => $row->reference, 'customer' => $row->customer, 'commissionAmount' => number_format((float) $row->commissionAmount, 2),
                    'status' => 'PENDING', 'open' => route('travel.commissions', [], false),
                ])->all();
        }
        if (in_array($scope, ['all', 'attendance'], true) && $actor->allowsPermission('hr.attendance.view')) {
            $sections['attendance'] = DB::table('AtlasHrAttendance as attendance')->join('AtlasEmployee as employee', function ($join): void {
                $join->on('employee.id', '=', 'attendance.employeeId')->on('employee.accountBookId', '=', 'attendance.accountBookId');
            })
                ->where('attendance.accountBookId', $companyId)->where('employee.accountBookId', $companyId)->whereNull('attendance.clockOut')
                ->when(in_array($actor->role, ['CLERK', 'VIEWER'], true), fn ($query) => $query->where('employee.userId', $actor->user->id))
                ->orderBy('attendance.clockIn')->limit(25)->get(['attendance.clockIn', 'employee.fullName'])
                ->map(fn (object $row): array => [
                    'employee' => $row->fullName, 'clockIn' => $row->clockIn, 'status' => 'CLOCKED IN',
                    'open' => route('resources.index', ['module' => 'hr', 'resource' => 'attendance'], false),
                ])->all();
        }

        return $sections;
    }

    private function reminderUrl(string $targetType, string $targetId): string
    {
        return match ($targetType) {
            'BOOKING' => route('bookings.edit', ['id' => $targetId], false),
            'ENQUIRY' => route('enquiries.edit', ['id' => $targetId], false),
            'DEPARTURE' => route('departures.edit', ['id' => $targetId], false),
            default => route('travel.reminders', [], false),
        };
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function moduleRecords(AssistantActor $actor, string $module, string $resource, string $term, string $status): array
    {
        $definition = AtlasResources::definition($module, $resource);
        abort_unless($definition && in_array($actor->role, $definition['roles'], true), 403);
        abort_unless($actor->allowsPermission($this->resourceViewPermission($module, $resource)), 403);

        $query = DB::table($definition['table'])->where('accountBookId', $actor->companyId);
        if ($module === 'finance' && in_array($resource, ['cash-payments', 'cash-receipts'], true)) {
            $query->where('kind', $resource === 'cash-payments' ? 'PAYMENT' : 'RECEIPT');
        }
        $term = mb_substr(trim($term), 0, 100);
        if ($term !== '' && $definition['search'] !== []) {
            $query->where(function ($filter) use ($definition, $term): void {
                foreach ($definition['search'] as $column) {
                    $wrappedColumn = DB::connection()->getQueryGrammar()->wrap($column);
                    $filter->orWhereRaw('LOWER('.$wrappedColumn.') LIKE ?', ['%'.mb_strtolower(addcslashes($term, '%_\\')).'%']);
                }
            });
        }
        $status = mb_substr(trim($status), 0, 40);
        if ($status !== '' && in_array('status', $definition['columns'], true)) {
            $query->where('status', mb_strtoupper($status));
        }

        if ($actor->role === 'CLERK') {
            if ($module === 'travel' && $resource === 'enquiries') {
                $query->where('assignedToUserId', $actor->user->id);
            } elseif ($module === 'travel' && $resource === 'bookings') {
                $query->where('salesUserId', $actor->user->id);
            } elseif ($module === 'travel' && $resource === 'travellers') {
                $query->whereIn('id', DB::table('TravelBooking')->where('accountBookId', $actor->companyId)
                    ->where('salesUserId', $actor->user->id)->select('customerId'));
            }
        }

        if ($module === 'hr' && in_array($actor->role, ['CLERK', 'VIEWER'], true)) {
            $employeeScope = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId);
            if (in_array($resource, ['leave', 'claims'], true)) {
                $employeeScope->where(fn ($scope) => $scope->where('userId', $actor->user->id)->orWhere('managerUserId', $actor->user->id));
            } else {
                $employeeScope->where('userId', $actor->user->id);
            }
            $query->whereIn('employeeId', $employeeScope->select('id'));
        }

        $columns = array_values(array_unique(['id', ...$definition['columns']]));
        $rows = $query->select($columns)->orderBy(
            $definition['order'],
            in_array($definition['order'], ['fullName', 'name'], true) ? 'asc' : 'desc',
        )->limit(30)->get();
        $routeParameters = ['module' => $module, 'resource' => $resource];
        if ($term !== '') {
            $routeParameters['search'] = $term;
        }
        $openUrl = match ($resource) {
            'customers', 'suppliers' => route('finance.parties.index', ['kind' => $resource], false),
            'banks' => route('finance.reconciliations.index', [], false),
            'cash-payments' => route('finance.cash-payments', [], false),
            'cash-receipts' => route('finance.cash-receipts', [], false),
            'transfers' => route('finance.transfers', [], false),
            'credit-notes', 'debit-notes' => route('finance.adjustments', [], false),
            'recurring' => route('finance.recurring', [], false),
            'inventory' => route('finance.inventory', [], false),
            'sales-orders', 'purchase-orders' => route('finance.orders', [], false),
            default => route('resources.index', $routeParameters, false),
        };
        $records = $rows->map(function (object $row) use ($module, $resource, $openUrl): array {
            $record = [...(array) $row, 'open' => $openUrl];
            if ($module === 'travel' && $resource === 'packages') {
                $record['itinerary'] = DB::table('TravelItineraryDay')->where('packageId', $row->id)
                    ->orderBy('dayNumber')->get(['dayNumber', 'title', 'description', 'meals'])->map(fn (object $day): array => (array) $day)->all();
            }

            return $record;
        })->all();

        return [$resource => $records];
    }

    private function resourceViewPermission(string $module, string $resource): string
    {
        if ($module === 'finance') {
            return match ($resource) {
                'banks', 'cash-payments', 'cash-receipts', 'transfers' => 'finance.banks.view',
                'credit-notes', 'debit-notes' => 'finance.adjustments.view',
                'sales-orders', 'purchase-orders' => 'finance.orders.view',
                default => $module.'.'.$resource.'.view',
            };
        }

        if ($module === 'settings' && $resource === 'whatsapp') {
            return 'settings.view';
        }

        return $module.'.'.$resource.'.view';
    }

    private function bookingDetails(AssistantActor $actor, string $reference): array
    {
        $query = DB::table('TravelBooking as booking')->leftJoin('TravelCustomer as customer', function ($join): void {
            $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
        })
            ->leftJoin('TravelPackage as package', function ($join): void {
                $join->on('package.id', '=', 'booking.packageId')->on('package.accountBookId', '=', 'booking.accountBookId');
            })->where('booking.accountBookId', $actor->companyId)
            ->when($actor->role === 'CLERK', fn ($builder) => $builder->where('booking.salesUserId', $actor->user->id));
        $term = trim($reference);
        if ($term !== '') {
            $query->where(fn ($builder) => $builder->where('booking.reference', $term)->orWhere('booking.id', $term));
        }
        $rows = $query->limit(2)->get(['booking.id', 'booking.reference', 'booking.status', 'booking.total', 'booking.travelers', 'booking.requestedDepartureDate', 'booking.departureId', 'customer.name as customer', 'customer.email', 'customer.phone', 'package.name as package']);
        if ($rows->count() !== 1) {
            return ['needs_selection' => true, 'candidates' => $rows->map(fn ($row) => ['reference' => $row->reference, 'customer' => $row->customer, 'package' => $row->package])->all()];
        }
        $booking = (array) $rows->first();
        $booking['passengers'] = DB::table('TravelPassenger')->where('bookingId', $booking['id'])->get()->map(fn ($row) => (array) $row)->all();
        $booking['url'] = route('bookings.edit', ['id' => $booking['id']], false);

        return ['booking' => $booking];
    }

    private function outstanding(AssistantActor $actor, string $term): array
    {
        $query = DB::table('TravelBooking as booking')->join('CustomerInvoice as invoice', function ($join): void {
            $join->on('invoice.id', '=', 'booking.financeInvoiceId')->on('invoice.accountBookId', '=', 'booking.accountBookId');
        })
            ->join('TravelCustomer as customer', function ($join): void {
                $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
            })->where('booking.accountBookId', $actor->companyId)
            ->where('invoice.accountBookId', $actor->companyId)->where('booking.status', 'CONFIRMED')->whereNotIn('invoice.status', ['PAID', 'VOID'])
            ->when($actor->role === 'CLERK', fn ($builder) => $builder->where('booking.salesUserId', $actor->user->id));
        if ($term !== '') {
            $like = '%'.trim($term).'%';
            $query->where(fn ($builder) => $builder->where('booking.reference', 'like', $like)->orWhere('customer.name', 'like', $like)->orWhere('invoice.number', 'like', $like));
        }

        return ['payments' => $query->orderByDesc('booking.createdAt')->limit(50)->get(['booking.reference', 'customer.name as customer', 'invoice.number as invoice', 'invoice.currency', 'invoice.balance', 'invoice.dueDate'])
            ->map(fn ($row) => (array) $row)->all()];
    }

    private function resolveEmployee(AssistantActor $actor, ?string $name): ?object
    {
        $query = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('employmentStatus', 'ACTIVE');
        if (! in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)) {
            $query->where('userId', $actor->user->id);
        } elseif ($name) {
            $query->whereRaw('LOWER("fullName") = ?', [mb_strtolower(trim($name))]);
        } else {
            $query->where('userId', $actor->user->id);
        }
        $rows = $query->limit(2)->get();

        return $rows->count() === 1 ? $rows->first() : null;
    }

    private function messageAttachment(AssistantActor $actor, ?string $messageId, ?string $attachmentId): ?object
    {
        if (! $attachmentId && $messageId) {
            $attachmentId = DB::table('atlas_ai_attachments as attachment')->join('atlas_ai_messages as message', 'message.id', '=', 'attachment.message_id')
                ->join('atlas_ai_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
                ->where('conversation.account_book_id', $actor->companyId)->where('conversation.user_id', $actor->user->id)->where('message.id', $messageId)->value('attachment.id');
        }
        if (! $attachmentId) {
            return null;
        }
        $query = DB::table('atlas_ai_attachments as attachment')->join('atlas_ai_messages as message', 'message.id', '=', 'attachment.message_id')
            ->join('atlas_ai_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->where('conversation.account_book_id', $actor->companyId)->where('conversation.user_id', $actor->user->id)->where('attachment.id', $attachmentId);
        if ($messageId) {
            $conversationId = DB::table('atlas_ai_messages')->where('id', $messageId)->value('conversation_id');
            $query->where('conversation.id', $conversationId);
        }

        return $query->first(['attachment.*']);
    }
}
