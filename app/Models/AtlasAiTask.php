<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AtlasAiTask extends Model
{
    /** @use HasFactory<\Database\Factories\AtlasAiTaskFactory> */
    use HasFactory;

    protected $table = 'atlas_ai_tasks';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'resolved_records' => 'array', 'supplied_fields' => 'array', 'missing_fields' => 'array',
            'planned_steps' => 'array', 'result' => 'array', 'completed_at' => 'immutable_datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AtlasAiConversation::class, 'conversation_id');
    }

    public function sourceMessage(): BelongsTo
    {
        return $this->belongsTo(AtlasAiMessage::class, 'source_message_id');
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(AtlasAiProposal::class, 'proposal_id');
    }
}
