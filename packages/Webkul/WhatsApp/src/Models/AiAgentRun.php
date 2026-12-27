<?php

namespace Webkul\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One decision of the agent (for now, only from the "Testar" tab): what it was asked, what it
 * decided and what it cost.
 */
class AiAgentRun extends Model
{
    public const ACTIONS = ['responder', 'humano', 'silencio'];

    protected $table = 'ai_agent_runs';

    protected $fillable = ['question', 'answer', 'action', 'reason', 'sources_used', 'input_tokens', 'output_tokens', 'error', 'conversation_id', 'message_id'];

    protected $casts = [
        'sources_used' => 'array',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
    ];
}
