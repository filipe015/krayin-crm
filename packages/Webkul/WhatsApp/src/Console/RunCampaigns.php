<?php

namespace Webkul\WhatsApp\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Webkul\WhatsApp\Support\Campaigns\CampaignRunner;
use Webkul\WhatsApp\Support\Campaigns\CampaignSchema;

class RunCampaigns extends Command
{
    protected $signature = 'whatsapp:run-campaigns';

    protected $description = 'Send the next messages of the running WhatsApp campaigns';

    public function handle(CampaignRunner $runner): int
    {
        // Before the migration: nothing to do, and no error for the scheduler.
        if (! CampaignSchema::ready()) {
            $this->info('Campaign tables not found: run the migrations to use campaigns.');

            return self::SUCCESS;
        }

        // withoutOverlapping() only covers the scheduler of one server: a manual run or a second
        // server must not release the same minute again.
        $lock = Cache::lock('whatsapp:run-campaigns', 600);

        if (! $lock->get()) {
            $this->info('Another campaign pass is still running.');

            return self::SUCCESS;
        }

        try {
            $this->info($runner->run().' campaign message(s) released.');
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
