<?php

namespace App\Services\Assistant;

interface AssistantAction
{
    public function name(): string;

    public function schemaVersion(): int;

    public function mutates(): bool;

    public function authorize(AssistantActor $actor, array $arguments): void;

    /** @return array<string, mixed> */
    public function validate(AssistantActor $actor, array $arguments, ?string $messageId = null): array;

    /** @return array<string, mixed> */
    public function preview(AssistantActor $actor, array $arguments): array;

    /** @return array<string, mixed> */
    public function fingerprint(AssistantActor $actor, array $arguments): array;

    /** @return array<string, mixed> */
    public function execute(AssistantActor $actor, array $arguments, string $idempotencyKey): array;

    /** @return array<string, mixed> */
    public function read(AssistantActor $actor, array $arguments): array;
}
