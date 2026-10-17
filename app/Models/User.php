<?php

namespace App\Models;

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
}
