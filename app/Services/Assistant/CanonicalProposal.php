<?php

namespace App\Services\Assistant;

final class CanonicalProposal
{
    /** @param array<string, mixed> $executableContent */
    public static function hash(array $executableContent): string
    {
        return hash('sha256', json_encode(self::canonicalize($executableContent), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::canonicalize(...), $value);
        }
        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }

        return $value;
    }
}
