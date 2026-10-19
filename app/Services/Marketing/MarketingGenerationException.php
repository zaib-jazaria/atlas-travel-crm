<?php

namespace App\Services\Marketing;

use RuntimeException;

final class MarketingGenerationException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 502, ?\Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
