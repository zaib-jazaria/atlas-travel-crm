<?php

namespace App\Ai\Tools;

use App\Services\Assistant\AssistantActor;
use App\Services\Assistant\AssistantToolActionRunner;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

final class SearchMyAtlasRecords implements Tool
{
    public function __construct(private AssistantActor $actor, private string $messageId, private string $taskId) {}

    public function name(): string
    {
        return 'search_myatlas_travel_hr_records';
    }

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): Stringable|string
    {
        return 'Search live, permission-scoped MyAtlas Travel or HR records. Use this tool before answering questions about current records. Only Travel and HR resources are supported here. Never search other companies or request private identity, bank or salary fields.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        $values = $request->validate([
            'module' => ['required', 'string', 'in:travel,hr'],
            'resource' => ['required', 'string', 'max:40'],
            'query' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:40'],
        ]);
        $arguments = [
            'module' => $values['module'], 'resource' => $values['resource'],
            'query' => $values['query'] ?? '', 'status' => $values['status'] ?? '',
        ];
        abort_unless(in_array($values['module'], ['travel', 'hr'], true), 422);
        $result = app(AssistantToolActionRunner::class)->run($this->actor, $this->messageId, $this->taskId, 'module.records.v1', $arguments);

        return json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"outcome":"failed"}';
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'module' => $schema->string()->enum(['travel', 'hr'])->description('MyAtlas module to search.')->required(),
            'resource' => $schema->string()->description('Exact resource name, for example bookings, departures, leave, claims, attendance or payroll.')->required(),
            'query' => $schema->string()->description('Name, reference, or concise search phrase. Omit for a list.')->nullable(),
            'status' => $schema->string()->description('Optional exact status filter when the user specifies one.')->nullable(),
        ];
    }
}
