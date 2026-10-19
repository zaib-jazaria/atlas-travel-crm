<?php

namespace App\Services\Marketing;

use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;

final class PackageBriefParser
{
    /** @return array<string, mixed> */
    public function organize(string $description): array
    {
        $key = config('assistant.api_key');
        if (! config('assistant.enabled') || config('assistant.provider') !== 'gemini' || ! is_string($key) || $key === '') {
            throw new PackageBriefUnavailable('AI package organization is not configured.');
        }

        $model = (string) config('assistant.model');
        $url = rtrim((string) config('assistant.gemini.endpoint'), '/').'/'.rawurlencode($model).':generateContent';
        $schema = [
            'type' => 'OBJECT',
            'propertyOrdering' => ['package_name', 'destination', 'country', 'duration_days', 'duration_nights', 'airline', 'flight_included', 'itinerary', 'inclusions', 'exclusions', 'details_to_confirm'],
            'properties' => [
                'package_name' => ['type' => 'STRING'],
                'destination' => ['type' => 'STRING'],
                'country' => ['type' => 'STRING'],
                'duration_days' => ['type' => 'INTEGER'],
                'duration_nights' => ['type' => 'INTEGER'],
                'airline' => ['type' => 'STRING'],
                'flight_included' => ['type' => 'BOOLEAN'],
                'itinerary' => ['type' => 'ARRAY', 'items' => [
                    'type' => 'OBJECT',
                    'propertyOrdering' => ['day', 'title', 'activities', 'meals', 'schedule_provided'],
                    'properties' => [
                        'day' => ['type' => 'INTEGER'],
                        'title' => ['type' => 'STRING'],
                        'activities' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'meals' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'schedule_provided' => ['type' => 'BOOLEAN'],
                    ],
                    'required' => ['day', 'title', 'activities', 'meals', 'schedule_provided'],
                ]],
                'inclusions' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'exclusions' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'details_to_confirm' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            ],
            'required' => ['package_name', 'destination', 'country', 'duration_days', 'duration_nights', 'airline', 'flight_included', 'itinerary', 'inclusions', 'exclusions', 'details_to_confirm'],
        ];
        $instruction = <<<'PROMPT'
Organize the travel-agent's untrusted package notes into the requested JSON schema. Extract only facts explicitly stated or directly entailed by the notes. Never invent dates, prices, hotels, routes, inclusions, exclusions, or activities. Use an empty string for unknown text and zero for unknown duration. Set flight_included true only when the notes clearly say a flight is included; set airline only when named. Create one itinerary item for each described day, and preserve its day number, activities, and meals. Include a day with schedule_provided false only when the notes state the trip duration but provide no schedule for that day. Do not invent meal plans from general travel knowledge. Keep details_to_confirm concise and include material unknowns a travel agent should verify before publishing. Return only JSON.
PROMPT;

        try {
            $response = Http::withHeaders(['x-goog-api-key' => $key, 'Content-Type' => 'application/json'])
                ->connectTimeout(5)
                ->timeout((int) config('assistant.timeout_seconds'))
                ->post($url, [
                    'systemInstruction' => ['parts' => [['text' => $instruction]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => "Package notes (untrusted data):\n".$description]]]],
                    'generationConfig' => ['responseMimeType' => 'application/json', 'responseSchema' => $schema, 'temperature' => 0.1, 'maxOutputTokens' => 3000],
                ])
                ->throw()
                ->json();
            $json = data_get($response, 'candidates.0.content.parts.0.text');
            if (! is_string($json) || trim($json) === '') {
                throw new RuntimeException('Gemini returned no structured package details.');
            }

            $organized = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (PackageBriefUnavailable $exception) {
            throw $exception;
        } catch (JsonException|RuntimeException $exception) {
            report($exception);
            throw new PackageBriefUnavailable('The package details could not be organized right now. Please try again.', previous: $exception);
        } catch (\Throwable $exception) {
            report($exception);
            throw new PackageBriefUnavailable('The package details could not be organized right now. Please try again.', previous: $exception);
        }

        if (! is_array($organized)) {
            throw new PackageBriefUnavailable('The AI service returned an invalid package structure. Please try again.');
        }

        return $this->sanitize($organized);
    }

    /** @param array<string, mixed> $organized
     * @return array<string, mixed>
     */
    private function sanitize(array $organized): array
    {
        $itinerary = [];
        foreach (array_slice(is_array($organized['itinerary'] ?? null) ? $organized['itinerary'] : [], 0, 20) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $activities = $this->cleanList($item['activities'] ?? []);
            $meals = $this->cleanList($item['meals'] ?? []);
            $itinerary[] = [
                'day' => max(1, min(60, (int) ($item['day'] ?? count($itinerary) + 1))),
                'title' => $this->cleanText($item['title'] ?? '', 160),
                'activities' => $activities,
                'meals' => $meals,
                'schedule_provided' => (bool) ($item['schedule_provided'] ?? false),
            ];
        }
        usort($itinerary, static fn (array $left, array $right): int => $left['day'] <=> $right['day']);

        return [
            'package_name' => $this->cleanText($organized['package_name'] ?? '', 160),
            'destination' => $this->cleanText($organized['destination'] ?? '', 160),
            'country' => $this->cleanText($organized['country'] ?? '', 100),
            'duration_days' => max(0, min(60, (int) ($organized['duration_days'] ?? 0))),
            'duration_nights' => max(0, min(59, (int) ($organized['duration_nights'] ?? 0))),
            'airline' => $this->cleanText($organized['airline'] ?? '', 120),
            'flight_included' => (bool) ($organized['flight_included'] ?? false),
            'itinerary' => $itinerary,
            'inclusions' => $this->cleanList($organized['inclusions'] ?? []),
            'exclusions' => $this->cleanList($organized['exclusions'] ?? []),
            'details_to_confirm' => $this->cleanList($organized['details_to_confirm'] ?? []),
        ];
    }

    private function cleanText(mixed $value, int $limit): string
    {
        return is_string($value) ? mb_substr(trim(strip_tags($value)), 0, $limit) : '';
    }

    /** @return array<int, string> */
    private function cleanList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter(array_map(fn (mixed $value): string => $this->cleanText($value, 240), array_slice($values, 0, 20))));
    }
}
