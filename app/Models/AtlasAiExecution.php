<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AtlasAiExecution extends Model
{
    protected $table = 'atlas_ai_executions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['result' => 'array', 'affected_record_ids' => 'array', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
