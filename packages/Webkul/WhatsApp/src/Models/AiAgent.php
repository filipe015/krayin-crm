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

    /** How the agent leads the conversation; "proprio" uses the steps the person wrote. */
    public const PLAYBOOKS = ['nenhum', 'consultivo', 'spin', 'bant', 'proprio'];

    protected $table = 'ai_agents';

    protected $fillable = ['name', 'mode', 'provider', 'api_key', 'model', 'tone', 'sells', 'goal', 'never_do', 'disclose_ai', 'playbook', 'playbook_steps'];

    protected $hidden = ['api_key'];

    protected $attributes = [
        'mode' => 'desligado',
        'provider' => 'openai',
        'tone' => 'acolhedor',
        'disclose_ai' => true,
        'playbook' => 'nenhum',
    ];

    protected $casts = [
        'api_key' => 'encrypted',
        'disclose_ai' => 'boolean',
        'playbook_steps' => 'array',
    ];

    public function sources(): HasMany
    {
        return $this->hasMany(AiAgentSource::class, 'ai_agent_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiAgentRun::class, 'ai_agent_id');
    }

    /**
     * The steps of the chosen playbook, in order.
     *
     * @return list<array{title: string, text: string}>
     */
    public function playbookSteps(): array
    {
        return match ($this->playbook) {
            'proprio' => array_values((array) $this->playbook_steps),
            'nenhum', null => [],
            default => array_values((array) trans('whatsapp::app.ai_agent.playbook.models.'.$this->playbook.'.steps')),
        };
    }

    public function hasConnection(): bool
    {
        return filled($this->api_key) && filled($this->model);
    }
}
