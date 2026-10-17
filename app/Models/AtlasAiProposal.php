<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AtlasAiProposal extends Model
{
    protected $table = 'atlas_ai_proposals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'arguments' => 'array', 'preview' => 'array', 'missing_fields' => 'array', 'warnings' => 'array',
            'side_effects' => 'array', 'target_fingerprint' => 'array', 'expires_at' => 'immutable_datetime',
        ];
    }
}
