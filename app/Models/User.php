<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Notifiable;

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected $table = 'User';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $hidden = ['passwordHash', 'photoData'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'createdAt' => 'immutable_datetime',
            'updatedAt' => 'immutable_datetime',
        ];
    }

    public function getAuthPasswordName(): string
    {
        return 'passwordHash';
    }

    public function assignedRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function hasPermission(string $permission): bool
    {
        return $this->active && $this->assignedRole()
            ->whereHas('permissions', fn (Builder $query) => $query->where('permissions.name', $permission))->exists();
    }
}
