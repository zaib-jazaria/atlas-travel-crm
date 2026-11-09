<?php

namespace App\Models;

use App\Services\Auth\AgencyAccess;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\ValidationException;

class User extends Authenticatable
{
    use Notifiable;

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected $table = 'User';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $hidden = ['passwordHash', 'photoData'];

    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            if ($user->isDirty('accountBookId')) {
                throw ValidationException::withMessages(['accountBookId' => 'An account cannot be transferred between agency and central identities.']);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'is_platform_owner' => 'boolean',
            'createdAt' => 'immutable_datetime',
            'updatedAt' => 'immutable_datetime',
        ];
    }

    public function getAuthPasswordName(): string
    {
        return 'passwordHash';
    }

    public function isPlatformOwner(): bool
    {
        return $this->active && $this->accountBookId === null && $this->getAttribute('is_platform_owner') === true;
    }

    /** Tokens bind the identity and current email; identical emails in other agencies never share tokens. */
    public function getEmailForPasswordReset(): string
    {
        return 'identity:'.hash('sha256', ($this->accountBookId ?? 'platform')."\0".$this->id."\0".mb_strtolower(trim($this->email)));
    }

    /** Legacy data only; authorization uses memberships. */
    public function assignedRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(AtlasCompanyMembership::class, 'userId');
    }

    public function hasPermission(string $permission, ?string $companyId = null): bool
    {
        $companyId ??= request()->attributes->get('atlas.company')?->id
            ?? (request()->hasSession() ? request()->session()->get('atlas_account_book_id') : null);

        return is_string($companyId) && app(AgencyAccess::class)->allows($this, $companyId, $permission);
    }
}
