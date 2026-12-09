<?php

namespace Webkul\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The AI agent of one WhatsApp number. The API key goes in encrypted and never comes back out.
 */
class AiAgent extends Model
{
    public const MODES = ['desligado', 'sombra', 'sugestao', 'automatico'];

    /** Modes the screen shows as "em breve" and the server refuses. */
    public const MODES_AVAILABLE = ['desligado'];

    public const PROVIDERS = ['openai', 'openrouter'];

    public const TONES = ['acolhedor', 'direto', 'formal'];

    protected $table = 'ai_agents';

    protected $fillable = ['name', 'mode', 'provider', 'api_key', 'model', 'tone', 'sells', 'goal', 'never_do', 'disclose_ai'];

    protected $hidden = ['api_key'];

    protected $attributes = [
        'mode' => 'desligado',
        'provider' => 'openai',
        'tone' => 'acolhedor',
        'disclose_ai' => true,
    ];

    protected $casts = [
        'api_key' => 'encrypted',
        'disclose_ai' => 'boolean',
    ];

    public function sources(): HasMany
    {
        return $this->hasMany(AiAgentSource::class, 'ai_agent_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiAgentRun::class, 'ai_agent_id');
    }

    public function hasConnection(): bool
    {
        return filled($this->api_key) && filled($this->model);
    }
}
