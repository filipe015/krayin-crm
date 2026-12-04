<?php

namespace Webkul\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A piece of what the agent knows: free text, a question with its answer, or a table.
 */
class AiAgentSource extends Model
{
    public const TYPES = ['texto', 'faq', 'tabela'];

    protected $table = 'ai_agent_sources';

    protected $fillable = ['type', 'title', 'content', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
