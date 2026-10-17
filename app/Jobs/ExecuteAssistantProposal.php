<?php

namespace App\Jobs;

use App\Services\Assistant\AssistantProposalExecutor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ExecuteAssistantProposal implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;

    public int $tries = 1;

    public function __construct(public string $proposalId)
    {
        $this->onConnection((string) config('assistant.queue_connection'));
        $this->onQueue((string) config('assistant.queue'));
    }

    public function handle(AssistantProposalExecutor $executor): void
    {
        $executor->execute($this->proposalId);
    }
}
