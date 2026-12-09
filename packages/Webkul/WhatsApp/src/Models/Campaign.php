<?php

namespace Webkul\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A WhatsApp campaign: 1 to 3 approved templates sent by an official number to an audience of leads.
 */
class Campaign extends Model
{
    public const STATUSES = ['draft', 'running', 'paused', 'canceled', 'done'];

    public const SOURCE = 'campaign';

    public const MAX_STEPS = 3;

    protected $table = 'whatsapp_campaigns';

    protected $fillable = [
        'name',
        'session_id',
        'status',
        'filters',
        'exclude_active',
        'steps',
        'daily_cap',
        'window_start',
        'window_end',
        'optout_text',
        'audience',
        'pause_reason',
        'created_by',
        'started_at',
        'resumed_at',
        'finished_at',
    ];

    protected $casts = [
        'filters' => 'array',
        'steps' => 'array',
        'audience' => 'array',
        'exclude_active' => 'boolean',
        'daily_cap' => 'integer',
        'started_at' => 'datetime',
        'resumed_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(SessionProxy::modelClass(), 'session_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class, 'campaign_id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function stepList(): array
    {
        return array_values((array) ($this->steps ?? []));
    }
}
