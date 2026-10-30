<?php

namespace App\Ai\Tools;

use App\Services\Assistant\AssistantActor;
use App\Services\Assistant\AssistantToolActionRunner;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class PrepareTravelEnquiry implements Tool
{
    public function __construct(private AssistantActor $actor, private string $messageId, private string $taskId) {}

    public function name(): string
    {
        return 'prepare_travel_enquiry';
    }

    public function description(): Stringable|string
    {
        return 'Use this tool whenever the user asks to create or submit a new Travel enquiry. Do not answer with navigation instructions instead. Extract customer name, traveler count, destination, preferred travel date, contact details and notes from the current request and conversation. Send known values and leave unknown values out; Laravel checks duplicates and prepares the approval proposal. This tool never saves the enquiry by itself.';
    }

    public function handle(Request $request): Stringable|string
    {
        $values = $request->validate([
            'customerName' => ['nullable', 'string', 'max:150'],
            'customerEmail' => ['nullable', 'email', 'max:255'],
            'customerPhone' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', 'string', 'max:100'],
            'requestedDestination' => ['nullable', 'string', 'max:150'],
            'requestedTravelDate' => ['nullable', 'date_format:Y-m-d'],
            'travelers' => ['nullable', 'integer', 'min:1', 'max:200'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'followUpDate' => ['nullable', 'date_format:Y-m-d'],
            'assignedToName' => ['nullable', 'string', 'max:160'],
            'confirmDuplicate' => ['nullable', 'boolean'],
            'continueProposalId' => ['nullable', 'uuid'],
        ]);

        return json_encode(app(AssistantToolActionRunner::class)->run(
            $this->actor,
            $this->messageId,
            $this->taskId,
            'travel.enquiry.save.v1',
            $values,
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"outcome":"failed"}';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'customerName' => $schema->string()->nullable(),
            'customerEmail' => $schema->string()->nullable(),
            'customerPhone' => $schema->string()->nullable(),
            'source' => $schema->string()->nullable(),
            'requestedDestination' => $schema->string()->nullable(),
            'requestedTravelDate' => $schema->string()->nullable(),
            'travelers' => $schema->integer()->nullable(),
            'notes' => $schema->string()->nullable(),
            'followUpDate' => $schema->string()->nullable(),
            'assignedToName' => $schema->string()->nullable(),
            'confirmDuplicate' => $schema->boolean()->nullable(),
            'continueProposalId' => $schema->string()->nullable(),
        ];
    }
}
