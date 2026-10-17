<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AtlasAiUsageEntry extends Model
{
    protected $table = 'atlas_ai_usage_entries';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['metadata' => 'array', 'estimated_cost_myr' => 'decimal:6'];
    }
}
