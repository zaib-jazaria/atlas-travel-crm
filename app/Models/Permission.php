<?php

namespace App\Models;

use Database\Factories\PermissionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    /** @use HasFactory<PermissionFactory> */
    use HasFactory;

    protected $fillable = ['accountBookId', 'name', 'display_name', 'description'];

    public function roles(): BelongsToMany
    {
        $relation = $this->belongsToMany(Role::class, 'permission_role')->withTimestamps()
            ->whereColumn('permission_role.accountBookId', 'roles.accountBookId');

        return $this->exists ? $relation->withPivotValue('accountBookId', $this->accountBookId)
            ->where('roles.accountBookId', $this->accountBookId) : $relation;
    }
}
