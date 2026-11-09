<?php

namespace App\Services\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Eloquent\Builder;

class IdentityUserProvider extends EloquentUserProvider
{
    public function __construct(Hasher $hasher, string $model, private bool $platform = false)
    {
        parent::__construct($hasher, $model);
    }

    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        if (! $this->platform && (! is_string($credentials['accountBookId'] ?? null) || $credentials['accountBookId'] === '')) {
            return null;
        }

        return parent::retrieveByCredentials($credentials);
    }

    protected function newModelQuery(mixed $model = null): Builder
    {
        return parent::newModelQuery($model)->where('is_platform_owner', $this->platform)
            ->when($this->platform, fn (Builder $query) => $query->whereNull('accountBookId'), fn (Builder $query) => $query->whereNotNull('accountBookId'));
    }
}
