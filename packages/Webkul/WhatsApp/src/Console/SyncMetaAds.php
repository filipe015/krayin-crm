<?php

namespace Webkul\WhatsApp\Console;

use Illuminate\Console\Command;
use Throwable;
use Webkul\WhatsApp\Channels\Ads\MetaAdsException;
use Webkul\WhatsApp\Models\AdConnection;
use Webkul\WhatsApp\Support\MetaAdsSync;

/**
 * Runs every minute and works when there is something to do: a period asked for in the screen, or
 * the routine round of each active account every two hours. It stays out of the queue so a long
 * history load never holds back WhatsApp messages.
 */
class SyncMetaAds extends Command
{
    private const ROUTINE_MINUTES = 120;

    protected $signature = 'ads:sync-meta
        {--connection= : Only this connection id, right now}
        {--days= : Days back to read, right now}';

    protected $description = 'Bring spend and results of the connected Meta ad accounts';

    public function handle(MetaAdsSync $sync): int
    {
        $forced = $this->option('connection') !== null || $this->option('days') !== null;
        $failed = false;

        $connections = AdConnection::query()
            ->where('is_active', true)
            ->when($this->option('connection'), fn ($query, $id) => $query->whereKey($id))
            ->orderBy('id')
            ->get();

        foreach ($connections as $connection) {
            $due = $connection->requested_days
                || ! $connection->last_attempt_at
                || $connection->last_attempt_at->lte(now()->subMinutes(self::ROUTINE_MINUTES));

            if (! $forced && ! $due) {
                continue;
            }

            $days = (int) ($this->option('days') ?: $connection->requested_days ?: MetaAdsSync::ROUTINE_DAYS);
            $days = max(1, min($days, MetaAdsSync::HISTORY_DAYS));

            // Claimed before working: a new request made during the round is kept for the next one.
            $connection->forceFill(['requested_days' => null, 'status' => 'running', 'last_attempt_at' => now()])->save();

            try {
                $rows = $sync->sync($connection, $days);

                $connection->forceFill(['status' => 'ok', 'last_synced_at' => now(), 'last_rows' => $rows, 'last_error' => null])->save();

                $this->info(sprintf('act_%s: %d rows (%d days).', $connection->account_id, $rows, $days));
            } catch (Throwable $e) {
                $message = $e instanceof MetaAdsException ? $e->getMessage() : trans('whatsapp::app.ads_connections.unexpected_error');

                if (! $e instanceof MetaAdsException) {
                    report($e);
                }

                $connection->forceFill(['status' => 'error', 'last_error' => mb_substr($message, 0, 500)])->save();

                $this->error(sprintf('act_%s: %s', $connection->account_id, $message));
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
