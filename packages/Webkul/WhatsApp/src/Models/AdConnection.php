<?php

namespace Webkul\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A Meta ad account this installation reads by itself, with the token that opens it.
 */
class AdConnection extends Model
{
    public const FUNNEL_RULES = ['objective', 'custom_conversion'];

    protected $table = 'ad_connections';

    protected $fillable = ['account_id', 'name', 'access_token', 'funnel_rule', 'is_active', 'requested_days'];

    protected $hidden = ['access_token'];

    protected $casts = [
        'access_token'    => 'encrypted',
        'is_active'       => 'boolean',
        'requested_days'  => 'integer',
        'last_rows'       => 'integer',
        'last_attempt_at' => 'datetime',
        'last_synced_at'  => 'datetime',
    ];
}
