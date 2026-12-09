<?php

namespace Webkul\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A step sent to a recipient. Unique per (recipient, step): the same step is never sent twice.
 * Sent / delivered / read / failed come from the message.
 */
class CampaignSend extends Model
{
    protected $table = 'whatsapp_campaign_sends';

    protected $fillable = ['recipient_id', 'step', 'message_id'];

    protected $casts = ['step' => 'integer'];

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(CampaignRecipient::class, 'recipient_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(MessageProxy::modelClass(), 'message_id');
    }
}
