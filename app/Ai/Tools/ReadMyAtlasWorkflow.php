<?php

namespace App\Ai\Tools;

use App\Services\Assistant\AssistantActor;
use App\Services\Assistant\AssistantToolActionRunner;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class ReadMyAtlasWorkflow implements Tool
{
    private const ACTIONS = [
        'booking.search.v1', 'booking.details.v1', 'payment.outstanding.v1',
        'leave.balance.v1', 'leave.pending.v1', 'work.attention.v1', 'payroll.list.v1', 'travel.workflow.read.v1',
    ];

    public function __construct(private AssistantActor $actor, private string $messageId, private string $taskId) {}

    public function name(): string
    {
        return 'check_travel_hr_workflow';
    }

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): Stringable|string
    {
        return 'Read current company-scoped MyAtlas workflow data. For Travel, use travel.workflow.read.v1 with package_details, departure_availability, passengers, passenger_manifest, tour_operations, commissions, reminders, deposits, or booking_documents. For a monthly passenger total and passenger details, use passenger_manifest with departureMonth in YYYY-MM format. These return live data; explain it in clear prose and never expose raw JSON.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        $values = $request->validate([
            'action' => ['required', 'string', 'in:'.implode(',', self::ACTIONS)],
            'query' => ['nullable', 'string', 'max:100'], 'bookingReference' => ['nullable', 'string', 'max:80'],
            'employeeName' => ['nullable', 'string', 'max:180'], 'scope' => ['nullable', 'string', 'in:travel_reminders,leave_requests,claims,payroll,attendance'],
            'operation' => ['nullable', 'string', 'in:package_details,departure_availability,passengers,passenger_manifest,tour_operations,commissions,reminders,deposits,booking_documents'],
            'packageId' => ['nullable', 'uuid'], 'departureId' => ['nullable', 'uuid'], 'bookingId' => ['nullable', 'uuid'],
            'departureDate' => ['nullable', 'date_format:Y-m-d'],
            'departureMonth' => ['nullable', 'date_format:Y-m'],
        ]);
        $action = $values['action'];
        unset($values['action']);

        if ($action === 'work.attention.v1' && empty($values['scope'])) {
            $sections = [];
            foreach (['travel_reminders', 'leave_requests', 'claims', 'payroll', 'attendance'] as $scope) {
                $result = app(AssistantToolActionRunner::class)->run($this->actor, $this->messageId, $this->taskId, $action, ['scope' => $scope]);
                $sections = [...$sections, ...($result['data'] ?? [])];
            }

            return json_encode(['outcome' => 'read_complete', 'action' => $action, 'data' => $sections],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"outcome":"failed"}';
        }

        if ($action === 'travel.workflow.read.v1') {
            abort_unless(! empty($values['operation']), 422);
        }

        return json_encode(app(AssistantToolActionRunner::class)->run(
            $this->actor, $this->messageId, $this->taskId, $action, $values,
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"outcome":"failed"}';
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            'query' => $schema->string()->nullable(),
            'bookingReference' => $schema->string()->nullable(),
            'employeeName' => $schema->string()->nullable(),
            'scope' => $schema->string()->enum(['travel_reminders', 'leave_requests', 'claims', 'payroll', 'attendance'])->nullable(),
            'operation' => $schema->string()->enum(['package_details', 'departure_availability', 'passengers', 'passenger_manifest', 'tour_operations', 'commissions', 'reminders', 'deposits', 'booking_documents'])->nullable(),
            'packageId' => $schema->string()->nullable(), 'departureId' => $schema->string()->nullable(), 'bookingId' => $schema->string()->nullable(),
            'departureDate' => $schema->string()->nullable(),
            'departureMonth' => $schema->string()->nullable(),
        ];
    }
}
