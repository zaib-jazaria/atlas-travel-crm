<?php

namespace App\Services\Assistant;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class AssistantUsageBudget
{
    public function reserve(AssistantActor $actor, string $conversationId): string
    {
        $budget = (float) config('assistant.monthly_text_budget_myr');
        if ($budget <= 0) {
            throw new RuntimeException('The company monthly AI text budget is not configured.');
        }
        $estimated = $this->estimateMyr(8192, 1200);
        $now = now('Asia/Kuala_Lumpur');
        $monthStart = $now->copy()->startOfMonth()->utc();
        $monthEnd = $monthStart->copy()->addMonth();

        return DB::transaction(function () use ($actor, $conversationId, $estimated, $budget, $monthStart, $monthEnd): string {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["assistant-usage:{$actor->companyId}:{$monthStart->toDateString()}"]);
            }
            $spent = (float) DB::table('atlas_ai_usage_entries')->where('account_book_id', $actor->companyId)
                ->where('created_at', '>=', $monthStart)->where('created_at', '<', $monthEnd)->sum('estimated_cost_myr');
            if ($spent + $estimated > $budget) {
                throw new RuntimeException('The company monthly AI text budget has been reached.');
            }
            $id = (string) Str::uuid();
            DB::table('atlas_ai_usage_entries')->insert([
                'id' => $id, 'account_book_id' => $actor->companyId, 'user_id' => $actor->user->id,
                'conversation_id' => $conversationId, 'provider' => (string) config('assistant.provider'),
                'model' => (string) config('assistant.model'), 'input_tokens' => 8192, 'output_tokens' => 1200,
                'estimated_cost_myr' => $estimated, 'metadata' => json_encode(['reservation' => true, 'state' => 'RESERVED']),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    public function settle(string $usageId, array $usage): void
    {
        $actual = $this->estimateMyr((int) ($usage['input_tokens'] ?? 0), (int) ($usage['output_tokens'] ?? 0));
        DB::table('atlas_ai_usage_entries')->where('id', $usageId)->update([
            'input_tokens' => max(0, (int) ($usage['input_tokens'] ?? 0)), 'output_tokens' => max(0, (int) ($usage['output_tokens'] ?? 0)),
            'estimated_cost_myr' => $actual,
            'provider' => substr((string) ($usage['provider'] ?? config('assistant.provider')), 0, 40),
            'model' => substr((string) ($usage['model'] ?? config('assistant.model')), 0, 100),
            'metadata' => json_encode(['reservation' => false, 'state' => 'SETTLED']), 'updated_at' => now(),
        ]);
        $row = DB::table('atlas_ai_usage_entries')->where('id', $usageId)->first(['account_book_id', 'created_at']);
        $monthStart = $row ? Carbon::parse($row->created_at)->setTimezone('Asia/Kuala_Lumpur')->startOfMonth()->utc() : now()->startOfMonth();
        if ($row && (float) DB::table('atlas_ai_usage_entries')->where('account_book_id', $row->account_book_id)
            ->where('created_at', '>=', $monthStart)->where('created_at', '<', $monthStart->copy()->addMonth())
            ->sum('estimated_cost_myr') > (float) config('assistant.monthly_text_budget_myr')) {
            DB::table('atlas_ai_usage_entries')->where('id', $usageId)->update(['metadata' => json_encode(['reservation' => false, 'state' => 'OVER_BUDGET_RECONCILIATION'])]);
        }
    }

    private function estimateMyr(int $inputTokens, int $outputTokens): float
    {
        $usd = ($inputTokens * (float) config('assistant.gemini.input_usd_per_million_tokens')
            + $outputTokens * (float) config('assistant.gemini.output_usd_per_million_tokens')) / 1_000_000;

        $buffer = 1 + ((int) config('assistant.gemini.budget_buffer_percent') / 100);

        return round($usd * (float) config('assistant.gemini.usd_myr_rate') * $buffer, 6);
    }
}
