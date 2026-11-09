<?php

namespace App\Models;

use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    protected $fillable = ['accountBookId', 'name', 'display_name', 'description'];

    public function users(): HasMany
    {
        return $this->hasMany(AtlasCompanyMembership::class, 'role_id');
    }

    public function permissions(): BelongsToMany
    {
        $relation = $this->belongsToMany(Permission::class, 'permission_role')->withTimestamps()
            ->whereColumn('permission_role.accountBookId', 'permissions.accountBookId');

        return $this->exists ? $relation->withPivotValue('accountBookId', $this->accountBookId)
            ->where('permissions.accountBookId', $this->accountBookId) : $relation;
    }

    public function hasPermission(string $permission): bool
    {
        return $this->permissions()->where('permissions.name', $permission)->exists();
    }
}
