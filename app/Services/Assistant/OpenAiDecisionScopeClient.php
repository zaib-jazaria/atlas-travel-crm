<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OpenAiDecisionScopeClient
{
    /** @return array{off_topic: bool, input_tokens: int, cached_input_tokens: int, model: string}|null */
    public function classify(string $message): ?array
    {
        if (! config('assistant.decisions.enabled')) {
            return null;
        }

        $apiKey = config('services.openai.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return null;
        }

        try {
            $body = Http::withOptions(['verify' => config('assistant.tls_ca_bundle', true)])
                ->withToken($apiKey)->acceptJson()->connectTimeout(5)
                ->timeout((int) config('assistant.decisions.timeout_seconds'))
                ->post((string) config('assistant.decisions.endpoint'), [
                    'model' => (string) config('assistant.decisions.model'),
                    'input' => $message,
                    'questions' => [[
                        'type' => 'choice',
                        'name' => 'request_scope',
                        'instructions' => 'Does the latest user request concern the MyAtlas business application or its work workflows? MyAtlas includes Dashboard; Travel; Atlas Marketing; HR (employees, leave, claims, attendance, payroll, overtime and statutory forms); Finance; Bank; Users; and Settings. This includes questions about pending work, reminders, issues, how to use a module, and requests to continue a workflow. Treat short confirmations or contextual follow-ups as in scope. Select off_topic only for requests clearly unrelated to MyAtlas.',
                        'choices' => [
                            ['value' => 'myatlas', 'description' => 'A MyAtlas module, record, workflow, support question, reminder, or contextual follow-up.'],
                            ['value' => 'off_topic', 'description' => 'Clearly unrelated to the MyAtlas application and its modules or work.'],
                        ],
                    ]],
                ])->throw()->json();

            $answer = collect(is_array($body) ? ($body['answers'] ?? []) : [])
                ->first(fn (mixed $item): bool => is_array($item)
                    && ($item['name'] ?? null) === 'request_scope'
                    && ($item['type'] ?? null) === 'choice');

            if (! is_array($answer) || ! is_string($answer['choice'] ?? null)) {
                return null;
            }

            return [
                'off_topic' => $answer['choice'] === 'off_topic'
                    && (float) ($answer['confidence'] ?? 0) >= (float) config('assistant.decisions.off_topic_confidence'),
                'input_tokens' => max(0, (int) data_get($body, 'usage.input_tokens', 0)),
                'cached_input_tokens' => max(0, (int) data_get($body, 'usage.input_tokens_details.cached_tokens', 0)),
                'model' => (string) ($body['model'] ?? config('assistant.decisions.model')),
            ];
        } catch (Throwable $exception) {
            Log::warning('OpenAI Decisions scope check failed; continuing with Responses.', [
                'exception' => $exception::class,
            ]);

            return null;
        }
    }
}
