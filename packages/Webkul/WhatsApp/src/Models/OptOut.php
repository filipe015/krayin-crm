<?php

namespace Webkul\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A phone (canonical form) that asked not to receive campaigns or automatic follow-ups.
 */
class OptOut extends Model
{
    public const SOURCES = ['button', 'manual'];

    protected $table = 'whatsapp_optouts';

    protected $fillable = ['phone', 'source', 'campaign_id', 'created_by'];
}
