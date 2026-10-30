<?php

namespace App\Ai\Tools;

use App\Services\Assistant\AssistantActor;
use App\Services\Assistant\AssistantToolActionRunner;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class PrepareMyAtlasAction implements Tool
{
    private const MUTATING_ACTIONS = [
        'booking.create_quote.v1', 'booking.update_quote.v1', 'booking.confirm.v1', 'booking.share_quote_whatsapp.v1',
        'payment.record_receipt.v1', 'payment.allocate_deposit.v1', 'leave.apply.v1', 'leave.decide.v1',
        'claim.apply.v1', 'claim.decide.v1', 'payroll.period.open.v1', 'payroll.line.save.v1', 'package.create.v1', 'package.update.v1', 'package.itinerary.save.v1',
        'travel.enquiry.save.v1', 'travel.traveller.save.v1', 'travel.workflow.prepare.v1',
    ];

    public function __construct(private AssistantActor $actor, private string $messageId, private string $taskId) {}

    public function name(): string
    {
        return 'prepare_supported_myatlas_travel_hr_work';
    }

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): Stringable|string
    {
        return 'Prepare a supported MyAtlas Travel or HR change for review. Travel workflow actions include departure, passenger, room, tour cost, supplier allotment, commission and reminder operations. This tool never executes a business change. Use the exact operation and supplied fields. Laravel checks company scope, role, status, capacity and other existing rules; the user must approve the proposal.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        $values = $request->validate([
            'action' => ['required', 'string', 'in:'.implode(',', self::MUTATING_ACTIONS)],
            'customerName' => ['nullable', 'string', 'max:180'], 'customerEmail' => ['nullable', 'email', 'max:180'],
            'customerPhone' => ['nullable', 'string', 'max:40'], 'packageName' => ['nullable', 'string', 'max:180'],
            'channel' => ['nullable', 'in:email,whatsapp,both'],
            'packageId' => ['nullable', 'string', 'max:80'], 'departureDate' => ['nullable', 'date_format:Y-m-d'],
            'returnDate' => ['nullable', 'date_format:Y-m-d'], 'minimumPax' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'maximumPax' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'departureId' => ['nullable', 'string', 'max:80'], 'travelers' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sellUnitPrice' => ['nullable', 'numeric', 'min:0'], 'extraItems' => ['nullable', 'array', 'max:20'],
            'enquiryId' => ['nullable', 'string', 'max:80'], 'bookingReference' => ['nullable', 'string', 'max:80'],
            'bookingId' => ['nullable', 'string', 'max:80'], 'amount' => ['nullable', 'numeric', 'min:0.01'],
            'depositId' => ['nullable', 'uuid'], 'depositNumber' => ['nullable', 'string', 'max:80'],
            'date' => ['nullable', 'date_format:Y-m-d'], 'method' => ['nullable', 'string', 'max:60'],
            'reference' => ['nullable', 'string', 'max:100'], 'notes' => ['nullable', 'string', 'max:500'],
            'employeeId' => ['nullable', 'string', 'max:80'], 'employeeName' => ['nullable', 'string', 'max:180'],
            'leaveType' => ['nullable', 'string', 'max:80'], 'startDate' => ['nullable', 'date_format:Y-m-d'],
            'endDate' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['nullable', 'string', 'max:500'],
            'requestId' => ['nullable', 'string', 'max:80'], 'decision' => ['nullable', 'string', 'in:APPROVED,REJECTED'],
            'attachmentId' => ['nullable', 'string', 'max:80'], 'halfDay' => ['nullable', 'boolean'],
            'claimDate' => ['nullable', 'date_format:Y-m-d'], 'category' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'], 'distanceKm' => ['nullable', 'numeric', 'min:0'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'], 'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'runId' => ['nullable', 'string', 'max:80'], 'grossWages' => ['nullable', 'numeric', 'min:0'],
            'epfEmployee' => ['nullable', 'numeric', 'min:0'], 'epfEmployer' => ['nullable', 'numeric', 'min:0'],
            'socsoEmployee' => ['nullable', 'numeric', 'min:0'], 'socsoEmployer' => ['nullable', 'numeric', 'min:0'],
            'eisEmployee' => ['nullable', 'numeric', 'min:0'], 'eisEmployer' => ['nullable', 'numeric', 'min:0'],
            'pcb' => ['nullable', 'numeric', 'min:0'], 'cp38' => ['nullable', 'numeric', 'min:0'],
            'skbbkEmployee' => ['nullable', 'numeric', 'min:0'],
            'code' => ['nullable', 'string', 'max:32'], 'name' => ['nullable', 'string', 'max:120'],
            'destination' => ['nullable', 'string', 'max:160'], 'region' => ['nullable', 'string', 'max:100'],
            'durationDays' => ['nullable', 'integer', 'min:1', 'max:60'], 'durationNights' => ['nullable', 'integer', 'min:0', 'max:59'],
            'listPrice' => ['nullable', 'numeric', 'min:0', 'max:999999999'], 'promoPrice' => ['nullable', 'numeric', 'min:0'],
            'defaultMinPax' => ['nullable', 'integer', 'min:1', 'max:10000'], 'defaultMaxPax' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'benefits' => ['nullable', 'string', 'max:6000'], 'exclusions' => ['nullable', 'string', 'max:6000'],
            'specialRequirements' => ['nullable', 'string', 'max:4000'], 'route' => ['nullable', 'string', 'max:4000'],
            'commissionType' => ['nullable', 'in:PERCENT,FIXED'], 'commissionValue' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'commissionUnit' => ['nullable', 'in:PER_TRAVELER,PER_BOOKING'], 'continueProposalId' => ['nullable', 'uuid'],
            'dayId' => ['nullable', 'uuid'], 'dayNumber' => ['nullable', 'integer', 'min:1', 'max:60'],
            'itineraryTitle' => ['nullable', 'string', 'max:160'], 'itineraryDescription' => ['nullable', 'string', 'max:10000'],
            'meals' => ['nullable', 'string', 'max:160'],
            'enquiryId' => ['nullable', 'uuid'], 'travellerId' => ['nullable', 'uuid'], 'travelerName' => ['nullable', 'string', 'max:160'],
            'enquiryReference' => ['nullable', 'string', 'max:80'],
            'source' => ['nullable', 'string', 'max:100'], 'requestedDestination' => ['nullable', 'string', 'max:150'],
            'requestedTravelDate' => ['nullable', 'date_format:Y-m-d'], 'followUpDate' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'in:NEW,CONTACTED,QUOTED,WON,LOST,PLANNED,OPEN,FULL,CANCELLED,COMPLETED,ACTIVE,RELEASED,FINALIZED,APPROVED,PAID,VOID'], 'assignedToUserId' => ['nullable', 'string', 'max:80'],
            'assignedToName' => ['nullable', 'string', 'max:160'], 'confirmDuplicate' => ['nullable', 'boolean'],
            'operation' => ['nullable', 'string', 'in:save_departure,save_passenger,save_room,save_cost_component,save_allotment,update_commission,decide_commission,close_reminder'],
            'passengerId' => ['nullable', 'uuid'], 'fullName' => ['nullable', 'string', 'max:160'], 'gender' => ['nullable', 'string', 'max:20'],
            'dateOfBirth' => ['nullable', 'date_format:Y-m-d'], 'nationality' => ['nullable', 'string', 'size:2'],
            'visaStatus' => ['nullable', 'in:NOT_REQUIRED,PENDING_DOCS,SUBMITTED,APPROVED,REJECTED'],
            'passportChecked' => ['nullable', 'boolean'], 'visaDocsChecked' => ['nullable', 'boolean'], 'ticketChecked' => ['nullable', 'boolean'],
            'roomId' => ['nullable', 'uuid'], 'label' => ['nullable', 'string', 'max:80'], 'capacity' => ['nullable', 'integer', 'min:1', 'max:8'],
            'componentId' => ['nullable', 'uuid'], 'allotmentId' => ['nullable', 'uuid'],
            'type' => ['nullable', 'string', 'max:24'],
            'costBasis' => ['nullable', 'in:FIXED,PER_PAX'], 'quantity' => ['nullable', 'numeric', 'gt:0'],
            'originalCurrency' => ['nullable', 'string', 'size:3'], 'unitCostOriginal' => ['nullable', 'numeric', 'min:0'],
            'lockedFxRate' => ['nullable', 'numeric', 'gt:0'], 'currentFxRate' => ['nullable', 'numeric', 'gt:0'], 'supplierName' => ['nullable', 'string', 'max:160'],
            'blockedQuantity' => ['nullable', 'integer', 'min:1'], 'releasedQuantity' => ['nullable', 'integer', 'min:0'],
            'depositCurrency' => ['nullable', 'string', 'size:3'], 'depositAmount' => ['nullable', 'numeric', 'min:0'],
            'materializationDate' => ['nullable', 'date_format:Y-m-d'], 'releaseDeadlineDate' => ['nullable', 'date_format:Y-m-d'],
            'reminderId' => ['nullable', 'uuid'],
        ]);
        $actionName = $values['action'];
        unset($values['action']);

        return json_encode(app(AssistantToolActionRunner::class)->run(
            $this->actor, $this->messageId, $this->taskId, $actionName, $values,
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"outcome":"failed"}';
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(self::MUTATING_ACTIONS)->description('Supported workflow to prepare; never perform the write.')->required(),
            'customerName' => $schema->string()->nullable(), 'customerEmail' => $schema->string()->nullable(),
            'customerPhone' => $schema->string()->nullable(), 'packageName' => $schema->string()->nullable(),
            'channel' => $schema->string()->enum(['email', 'whatsapp', 'both'])->nullable(),
            'packageId' => $schema->string()->nullable(), 'departureDate' => $schema->string()->nullable(),
            'returnDate' => $schema->string()->nullable(), 'minimumPax' => $schema->integer()->nullable(), 'maximumPax' => $schema->integer()->nullable(),
            'departureId' => $schema->string()->nullable(), 'travelers' => $schema->integer()->nullable(),
            'sellUnitPrice' => $schema->number()->nullable(), 'extraItems' => $schema->array()->items($schema->object())->nullable(),
            'enquiryId' => $schema->string()->nullable(), 'bookingReference' => $schema->string()->nullable(),
            'bookingId' => $schema->string()->nullable(), 'amount' => $schema->number()->nullable(),
            'depositId' => $schema->string()->nullable(), 'depositNumber' => $schema->string()->nullable(),
            'date' => $schema->string()->nullable(), 'method' => $schema->string()->nullable(),
            'reference' => $schema->string()->nullable(), 'notes' => $schema->string()->nullable(),
            'employeeId' => $schema->string()->nullable(), 'employeeName' => $schema->string()->nullable(),
            'leaveType' => $schema->string()->nullable(), 'startDate' => $schema->string()->nullable(),
            'endDate' => $schema->string()->nullable(), 'reason' => $schema->string()->nullable(),
            'requestId' => $schema->string()->nullable(), 'decision' => $schema->string()->enum(['APPROVED', 'REJECTED'])->nullable(),
            'attachmentId' => $schema->string()->nullable(), 'halfDay' => $schema->boolean()->nullable(),
            'claimDate' => $schema->string()->nullable(), 'category' => $schema->string()->nullable(),
            'description' => $schema->string()->nullable(), 'distanceKm' => $schema->number()->nullable(),
            'year' => $schema->integer()->nullable(), 'month' => $schema->integer()->nullable(), 'runId' => $schema->string()->nullable(),
            'grossWages' => $schema->number()->nullable(), 'epfEmployee' => $schema->number()->nullable(),
            'epfEmployer' => $schema->number()->nullable(), 'socsoEmployee' => $schema->number()->nullable(),
            'socsoEmployer' => $schema->number()->nullable(), 'eisEmployee' => $schema->number()->nullable(),
            'eisEmployer' => $schema->number()->nullable(), 'pcb' => $schema->number()->nullable(),
            'cp38' => $schema->number()->nullable(), 'skbbkEmployee' => $schema->number()->nullable(),
            'code' => $schema->string()->nullable(), 'name' => $schema->string()->nullable(),
            'destination' => $schema->string()->nullable(), 'region' => $schema->string()->nullable(),
            'durationDays' => $schema->integer()->nullable(), 'durationNights' => $schema->integer()->nullable(),
            'listPrice' => $schema->number()->nullable(), 'promoPrice' => $schema->number()->nullable(),
            'defaultMinPax' => $schema->integer()->nullable(), 'defaultMaxPax' => $schema->integer()->nullable(),
            'benefits' => $schema->string()->nullable(), 'exclusions' => $schema->string()->nullable(),
            'specialRequirements' => $schema->string()->nullable(), 'route' => $schema->string()->nullable(),
            'commissionType' => $schema->string()->enum(['PERCENT', 'FIXED'])->nullable(), 'commissionValue' => $schema->number()->nullable(),
            'commissionUnit' => $schema->string()->enum(['PER_TRAVELER', 'PER_BOOKING'])->nullable(),
            'dayId' => $schema->string()->nullable(), 'dayNumber' => $schema->integer()->nullable(),
            'itineraryTitle' => $schema->string()->nullable(), 'itineraryDescription' => $schema->string()->nullable(),
            'meals' => $schema->string()->nullable(),
            'travellerId' => $schema->string()->nullable(), 'travelerName' => $schema->string()->nullable(),
            'enquiryReference' => $schema->string()->nullable(),
            'source' => $schema->string()->nullable(), 'requestedDestination' => $schema->string()->nullable(),
            'requestedTravelDate' => $schema->string()->nullable(), 'followUpDate' => $schema->string()->nullable(),
            'status' => $schema->string()->enum(['NEW', 'CONTACTED', 'QUOTED', 'WON', 'LOST', 'PLANNED', 'OPEN', 'FULL', 'CANCELLED', 'COMPLETED', 'ACTIVE', 'RELEASED', 'FINALIZED', 'APPROVED', 'PAID', 'VOID'])->nullable(),
            'assignedToUserId' => $schema->string()->nullable(), 'assignedToName' => $schema->string()->nullable(),
            'confirmDuplicate' => $schema->boolean()->nullable(),
            'continueProposalId' => $schema->string()->nullable(),
            'operation' => $schema->string()->enum(['save_departure', 'save_passenger', 'save_room', 'save_cost_component', 'save_allotment', 'update_commission', 'decide_commission', 'close_reminder'])->nullable(),
            'passengerId' => $schema->string()->nullable(), 'fullName' => $schema->string()->nullable(), 'gender' => $schema->string()->nullable(),
            'dateOfBirth' => $schema->string()->nullable(), 'nationality' => $schema->string()->nullable(),
            'visaStatus' => $schema->string()->enum(['NOT_REQUIRED', 'PENDING_DOCS', 'SUBMITTED', 'APPROVED', 'REJECTED'])->nullable(),
            'passportChecked' => $schema->boolean()->nullable(), 'visaDocsChecked' => $schema->boolean()->nullable(), 'ticketChecked' => $schema->boolean()->nullable(),
            'roomId' => $schema->string()->nullable(), 'label' => $schema->string()->nullable(), 'capacity' => $schema->integer()->nullable(),
            'componentId' => $schema->string()->nullable(), 'allotmentId' => $schema->string()->nullable(),
            'type' => $schema->string()->nullable(),
            'costBasis' => $schema->string()->enum(['FIXED', 'PER_PAX'])->nullable(), 'quantity' => $schema->number()->nullable(),
            'originalCurrency' => $schema->string()->nullable(), 'unitCostOriginal' => $schema->number()->nullable(),
            'lockedFxRate' => $schema->number()->nullable(), 'currentFxRate' => $schema->number()->nullable(), 'supplierName' => $schema->string()->nullable(),
            'blockedQuantity' => $schema->integer()->nullable(), 'releasedQuantity' => $schema->integer()->nullable(),
            'depositCurrency' => $schema->string()->nullable(), 'depositAmount' => $schema->number()->nullable(),
            'materializationDate' => $schema->string()->nullable(), 'releaseDeadlineDate' => $schema->string()->nullable(), 'reminderId' => $schema->string()->nullable(),
        ];
    }
}
