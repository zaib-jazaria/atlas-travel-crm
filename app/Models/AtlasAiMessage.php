<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AtlasAiMessage extends Model
{
    protected $table = 'atlas_ai_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['response_metadata' => 'array'];
    }
}
