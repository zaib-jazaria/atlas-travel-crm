<?php

namespace Database\Factories;

use App\Models\AtlasAiTask;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AtlasAiTask>
 */
class AtlasAiTaskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_book_id' => 'company-a', 'requesting_user_id' => 'user-a',
            'conversation_id' => (string) Str::uuid(), 'source_message_id' => (string) Str::uuid(),
            'title' => fake()->sentence(5), 'workflow_key' => 'travel.quote', 'module' => 'travel',
            'status' => 'IN_PROGRESS', 'resolved_records' => [], 'supplied_fields' => [], 'missing_fields' => [],
            'planned_steps' => [], 'correlation_id' => (string) Str::uuid(),
        ];
    }
}
