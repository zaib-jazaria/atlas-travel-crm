<?php

namespace App\Services\Assistant;

final class FakeModelClient implements ModelClient
{
    /** @param list<array<string, mixed>> $responses */
    public function __construct(private array $responses = []) {}

    public function interpret(string $message, array $context): array
    {
        $response = array_shift($this->responses);

        if (! is_array($response)) {
            throw new \RuntimeException('Fake assistant response was not configured.');
        }

        return [
            'response' => $response,
            'usage' => ['input_tokens' => 0, 'output_tokens' => 0, 'provider' => 'fake', 'model' => 'fake'],
        ];
    }
}
