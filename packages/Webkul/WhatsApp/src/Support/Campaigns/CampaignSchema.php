<?php

namespace Webkul\WhatsApp\Support\Campaigns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the campaign tables exist. Migrations do not run by themselves on deploy, so
 * everything that touches campaigns (incoming messages, the API, the scheduler, the screens)
 * asks first and carries on without them.
 */
final class CampaignSchema
{
    /**
     * @var list<string>
     */
    public static array $tables = ['whatsapp_campaigns', 'whatsapp_campaign_recipients', 'whatsapp_campaign_sends', 'whatsapp_optouts'];

    public const CACHE_KEY = 'whatsapp.campaigns.schema_ready';

    /**
     * Only a positive answer is remembered (in the process and in the cache, so a request does not
     * ask the database 4 times): a process that started before the migration picks the tables up as
     * soon as they exist. The cache is cleared after every migration run.
     */
    private static bool $ready = false;

    public static function ready(): bool
    {
        if (self::$ready) {
            return true;
        }

        try {
            if (Cache::get(self::CACHE_KEY) === self::signature()) {
                return self::$ready = true;
            }

            foreach (self::$tables as $table) {
                if (! Schema::hasTable($table)) {
                    return false;
                }
            }

            Cache::forever(self::CACHE_KEY, self::signature());
        } catch (\Throwable $exception) {
            report($exception);

            return false;
        }

        return self::$ready = true;
    }

    public static function flush(): void
    {
        self::$ready = false;

        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
            // No cache store yet (early boot): the process flag alone is enough.
        }
    }

    /**
     * Which tables the cached "yes" was about.
     */
    private static function signature(): string
    {
        return implode(',', self::$tables);
    }
}
