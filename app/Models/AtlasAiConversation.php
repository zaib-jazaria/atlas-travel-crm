<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AtlasAiConversation extends Model
{
    protected $table = 'atlas_ai_conversations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
