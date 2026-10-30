<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class AssistantUsageBudget
{
    public function reserve(AssistantActor $actor, string $conversationId): string
    {
        $budget = (float) config('assistant.monthly_text_budget_myr');
        if ($budget <= 0) {
            throw new RuntimeException('The company monthly AI budget is not configured.');
        }
        // Reserve for a bounded multi-step tool run, not just the first model call.
        $estimated = $this->estimateMyr(48_000, 8_000);
        $now = now('Asia/Kuala_Lumpur');
        $monthStart = $now->copy()->startOfMonth()->utc();
        $monthEnd = $monthStart->copy()->addMonth();

        return DB::transaction(function () use ($actor, $conversationId, $estimated, $budget, $monthStart, $monthEnd): string {
            DB::table('AccountBook')->where('id', $actor->companyId)->lockForUpdate()->first(['id']);
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["assistant-usage:{$actor->companyId}:{$monthStart->toDateString()}"]);
            }

            $spent = (float) DB::table('atlas_ai_usage_entries')->where('account_book_id', $actor->companyId)
                ->where('created_at', '>=', $monthStart)->where('created_at', '<', $monthEnd)->sum('estimated_cost_myr');
            if ($spent + $estimated > $budget) {
                throw new AssistantBudgetExceededException('The shared company AI budget of RM '.number_format($budget, 2).' for this month has been reached.');
            }

            $id = (string) Str::uuid();
            DB::table('atlas_ai_usage_entries')->insert([
                'id' => $id, 'account_book_id' => $actor->companyId, 'user_id' => $actor->user->id,
                'conversation_id' => $conversationId, 'provider' => (string) config('assistant.provider'),
                'model' => (string) config('assistant.model'), 'input_tokens' => 48_000, 'output_tokens' => 8_000,
                'estimated_cost_myr' => $estimated, 'metadata' => json_encode(['reservation' => true, 'state' => 'RESERVED']),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    /** @param array<string, mixed> $usage */
    public function settle(string $usageId, array $usage): void
    {
        $inputTokens = max(0, (int) ($usage['input_tokens'] ?? 0));
        $cachedInputTokens = min($inputTokens, max(0, (int) ($usage['cached_input_tokens'] ?? 0)));
        $outputTokens = max(0, (int) ($usage['output_tokens'] ?? 0));
        $actual = $this->estimateMyr($inputTokens, $outputTokens, $cachedInputTokens);
        DB::table('atlas_ai_usage_entries')->where('id', $usageId)->update([
            'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens, 'estimated_cost_myr' => $actual,
            'provider' => substr((string) ($usage['provider'] ?? config('assistant.provider')), 0, 40),
            'model' => substr((string) ($usage['model'] ?? config('assistant.model')), 0, 100),
            'metadata' => json_encode([
                'reservation' => false,
                'state' => 'SETTLED',
                'cached_input_tokens' => $cachedInputTokens,
                'decision_input_tokens' => max(0, (int) ($usage['decision_input_tokens'] ?? 0)),
            ]),
            'updated_at' => now(),
        ]);
    }

    public function release(string $usageId): void
    {
        DB::table('atlas_ai_usage_entries')->where('id', $usageId)->update([
            'input_tokens' => 0, 'output_tokens' => 0, 'estimated_cost_myr' => 0,
            'metadata' => json_encode(['reservation' => false, 'state' => 'RELEASED']), 'updated_at' => now(),
        ]);
    }

    /** @return array{budget_myr: float, company_used_myr: float, company_remaining_myr: float, user_used_myr: float, month_label: string} */
    public function summary(string $companyId, string $userId): array
    {
        $now = now('Asia/Kuala_Lumpur');
        $monthStart = $now->copy()->startOfMonth()->utc();
        $monthEnd = $monthStart->copy()->addMonth();
        $entries = DB::table('atlas_ai_usage_entries')->where('account_book_id', $companyId)
            ->where('created_at', '>=', $monthStart)->where('created_at', '<', $monthEnd);
        $companyUsed = (float) (clone $entries)->sum('estimated_cost_myr');
        $userUsed = (float) (clone $entries)->where('user_id', $userId)->sum('estimated_cost_myr');
        $budget = max(0, (float) config('assistant.monthly_text_budget_myr'));

        return [
            'budget_myr' => round($budget, 2),
            'company_used_myr' => round($companyUsed, 4),
            'company_remaining_myr' => round(max(0, $budget - $companyUsed), 4),
            'user_used_myr' => round($userUsed, 4),
            'month_label' => $now->isoFormat('MMMM YYYY'),
        ];
    }

    private function estimateMyr(int $inputTokens, int $outputTokens, int $cachedInputTokens = 0): float
    {
        $billableInputTokens = max(0, $inputTokens - $cachedInputTokens);
        $usd = ($billableInputTokens * (float) config('assistant.openai.input_usd_per_million_tokens')
            + $cachedInputTokens * (float) config('assistant.openai.cached_input_usd_per_million_tokens')
            + $outputTokens * (float) config('assistant.openai.output_usd_per_million_tokens')) / 1_000_000;
        $buffer = 1 + ((int) config('assistant.openai.budget_buffer_percent') / 100);

        return round($usd * (float) config('assistant.openai.usd_myr_rate') * $buffer, 6);
    }
}
