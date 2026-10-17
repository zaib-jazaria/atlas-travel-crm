<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AtlasAiApproval extends Model
{
    protected $table = 'atlas_ai_approvals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['decided_at' => 'immutable_datetime'];
    }
}
