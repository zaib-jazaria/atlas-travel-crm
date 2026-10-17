<?php

namespace App\Jobs;

use App\Services\Assistant\AssistantInterpretationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class InterpretAssistantMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 45;

    public int $tries = 2;

    public array $backoff = [5, 20];

    public function __construct(public string $messageId)
    {
        $this->onConnection((string) config('assistant.queue_connection'));
        $this->onQueue((string) config('assistant.queue'));
    }

    public function handle(AssistantInterpretationService $service): void
    {
        $service->handle($this->messageId);
    }
}
