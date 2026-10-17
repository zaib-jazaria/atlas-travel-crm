<?php

namespace App\Services\Assistant;

interface ModelClient
{
    /** @return array{response: array<string, mixed>, usage: array{input_tokens: int, output_tokens: int, provider: string, model: string}} */
    public function interpret(string $message, array $context): array;
}
