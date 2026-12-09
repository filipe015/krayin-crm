<?php

namespace Webkul\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One phone of a campaign. "step" counts the steps already sent.
 */
class CampaignRecipient extends Model
{
    public const STATUSES = ['pending', 'active', 'replied', 'handled', 'opted_out', 'failed', 'removed', 'done'];

    /**
     * Still in the sequence: something may be sent to them.
     */
    public const IN_SEQUENCE = ['pending', 'active'];

    protected $table = 'whatsapp_campaign_recipients';

    protected $fillable = [
        'campaign_id',
        'phone',
        'person_id',
        'lead_id',
        'stage_id',
        'conversation_id',
        'step',
        'status',
        'next_send_at',
        'replied_at',
        'error',
    ];

    protected $casts = [
        'step' => 'integer',
        'next_send_at' => 'datetime',
        'replied_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }

    public function sends(): HasMany
    {
        return $this->hasMany(CampaignSend::class, 'recipient_id');
    }
}
