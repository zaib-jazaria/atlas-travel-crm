<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Throwable;

final class SqlReportService
{
    public function __construct(private SqlReportCatalog $catalog, private SqlReportValidator $validator, private SqlReportExecutor $executor) {}

    public function available(): bool
    {
        return (bool) config('sql_reporting.enabled') && config('database.connections.ai_readonly.driver') === 'pgsql'
            && filled(config('database.connections.ai_readonly.database')) && filled(config('database.connections.ai_readonly.username'))
            && filled(config('database.connections.ai_readonly.password'));
    }

    /** @return array<string, mixed> */
    public function context(AssistantActor $actor, string $question): array
    {
        if (! $this->available()) {
            return ['available' => false];
        }
        try {
            return ['available' => true, ...$this->catalog->context($actor, $question)];
        } catch (Throwable) {
            Log::warning('ai_sql.schema_unavailable', ['user_id' => $actor->user->id, 'company_id' => $actor->companyId]);

            return ['available' => false];
        }
    }

    /** @param array<string, mixed> $arguments
     * @return array{reply: string, metadata: array<string, mixed>}
     */
    public function answer(AssistantActor $actor, array $arguments, string $language, string $requestId): array
    {
        $started = hrtime(true);
        $log = ['user_id' => $actor->user->id, 'company_id' => $actor->companyId, 'request_id' => $requestId,
            'model' => config('assistant.model'), 'classification' => 'readonly_report'];
        try {
            if (! $this->available()) {
                throw new InvalidArgumentException('not_configured');
            }
            $status = $arguments['reportStatus'] ?? 'unsupported';
            if ($status === 'clarification') {
                $message = $arguments['clarification'] ?? '';
                if (! is_string($message) || trim($message) === '') {
                    throw new InvalidArgumentException('invalid_clarification');
                }
                Log::info('ai_sql.clarification', $log);

                return ['reply' => mb_substr(strip_tags($message), 0, 800), 'metadata' => ['intent' => 'clarification', 'action_name' => 'report.sql.v1']];
            }
            if ($status !== 'query') {
                throw new InvalidArgumentException('unsupported_report');
            }
            $key = 'ai-sql:'.$actor->companyId.':'.$actor->user->id;
            if (RateLimiter::tooManyAttempts($key, (int) config('sql_reporting.requests_per_minute', 8))) {
                throw new InvalidArgumentException('rate_limited');
            }
            RateLimiter::hit($key, 60);
            if (! is_string($arguments['sql'] ?? null) || ! is_array($arguments['parameters'] ?? null)) {
                throw new InvalidArgumentException('malformed_report');
            }
            $sources = $this->catalog->authorized($actor);
            $query = $this->validator->validate($arguments['sql'], $arguments['parameters'], $sources);
            $result = $this->executor->execute($query);
            $count = count($result['rows']);
            Log::info('ai_sql.completed', [...$log, 'validation' => 'accepted', 'duration_ms' => round((hrtime(true) - $started) / 1000000), 'row_count' => $count, 'truncated' => $result['truncated']]);
            $reply = $language === 'ms'
                ? ($count === 0 ? 'Tiada rekod sepadan ditemui untuk laporan ini.' : 'Laporan ini memulangkan '.$count.' baris. Nilai sebenar ditunjukkan di bawah.')
                : ($count === 0 ? 'No matching records were found for this report.' : 'This report returned '.$count.' rows. The actual results are shown below.');
            if ($result['truncated']) {
                if ($count === 0) {
                    $reply = $language === 'ms' ? 'Keputusan laporan melebihi had saiz.' : 'The report results exceed the response size limit.';
                }
                $reply .= $language === 'ms' ? ' Keputusan dihadkan; kecilkan julat tarikh atau penapis. Ini bukan jumlah semua rekod.' : ' Results are limited; narrow the date range or filters. This is not the total count of all matching records.';
            }

            return ['reply' => $reply, 'metadata' => ['intent' => 'readonly_report', 'action_name' => 'report.sql.v1',
                'data' => ['report' => $result['rows']], 'report' => ['returned_rows' => $count, 'truncated' => $result['truncated'], 'timezone' => 'Asia/Kuala_Lumpur',
                    'contains_claim_requests' => in_array('hr_claims', $query['sources'], true),
                    'contains_leave_requests' => in_array('hr_leave', $query['sources'], true)]]];
        } catch (Throwable $exception) {
            $category = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'execution_unavailable';
            Log::warning('ai_sql.denied', [...$log, 'validation' => 'denied', 'category' => $category, 'duration_ms' => round((hrtime(true) - $started) / 1000000)]);

            return ['reply' => $language === 'ms'
                ? 'Laporan itu tidak dapat dijalankan dengan selamat. Sila semak akses anda, kecilkan permintaan atau gunakan laporan MyAtlas sedia ada.'
                : 'That report could not be run safely. Check your access, narrow the request, or use the existing MyAtlas reports.',
                'metadata' => ['intent' => 'unsupported', 'action_name' => 'report.sql.v1']];
        }
    }
}
