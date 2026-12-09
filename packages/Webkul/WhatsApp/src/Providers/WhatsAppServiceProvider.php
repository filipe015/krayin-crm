<?php

namespace Webkul\WhatsApp\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Webkul\WhatsApp\Console\FailStuckMessages;
use Webkul\WhatsApp\Console\RunCampaigns;
use Webkul\WhatsApp\Console\SendScheduledMessages;
use Webkul\WhatsApp\Console\SyncAppointmentReminders;
use Webkul\WhatsApp\Console\SyncMetaAds;

class WhatsAppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/whatsapp.php', 'whatsapp');
        $this->mergeConfigFrom(__DIR__.'/../Config/legal.php', 'legal');
        $this->mergeConfigFrom(__DIR__.'/../Config/menu.php', 'menu.admin');
        $this->mergeConfigFrom(__DIR__.'/../Config/acl.php', 'acl');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        // The "campaign tables exist" answer is cached: a migration run (up or down) asks again.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\MigrationsEnded::class, fn () => \Webkul\WhatsApp\Support\Campaigns\CampaignSchema::flush());

        // A deal created from the full form (a page that reloads) asks the booking card once the next page is up.
        \Illuminate\Support\Facades\Event::listen('lead.create.after', function ($lead) {
            if (request()->hasSession() && auth()->guard('user')->check()) {
                session()->flash('agenda_prompt_lead_id', $lead->id);
            }
        });

        // A deal won in a pipeline can open a card in another one (Configurações → Regras de funil), from wherever the win happens.
        \Webkul\Lead\Models\Lead::updated(function ($lead) {
            if ($lead->wasChanged('lead_pipeline_stage_id')) {
                \Webkul\WhatsApp\Support\FunnelPassage::handle($lead);
            }
        });

        // Outgoing webhooks: lead and appointment events.
        \Webkul\WhatsApp\Api\Support\WebhookEvents::register();

        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'whatsapp');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'whatsapp');

        Route::middleware('api')
            ->prefix(config('app.admin_path').'/whatsapp')
            ->group(__DIR__.'/../Routes/webhook.php');

        // Public legal pages for the Meta App Review (privacy, terms, data deletion).
        Route::middleware('web')->group(__DIR__.'/../Routes/legal.php');

        // Meta's data deletion callback: "api" group (no session, no CSRF), like the Cloud webhook.
        Route::middleware(['api', 'throttle:60,1'])
            ->post('meta/data-deletion', \Webkul\WhatsApp\Http\Controllers\MetaDataDeletionController::class)
            ->name('legal.meta.data-deletion');

        // Public REST API (API key, not the admin session). Limited per key/IP.
        Route::middleware(['api', 'throttle:120,1', \Webkul\WhatsApp\Api\Http\Middleware\AuthenticateApiKey::class])
            ->prefix('api/v1')
            ->group(__DIR__.'/../Routes/api.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/leads')
            ->group(__DIR__.'/../Routes/admin.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/agenda')
            ->group(__DIR__.'/../Routes/agenda.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/settings/agenda')
            ->group(__DIR__.'/../Routes/agenda-settings.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/settings/funnel-rules')
            ->group(__DIR__.'/../Routes/funnel-rules.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/settings/lost-reasons')
            ->group(__DIR__.'/../Routes/lost-reasons.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/settings/whatsapp-leads')
            ->group(__DIR__.'/../Routes/lead-settings.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/ads')
            ->group(__DIR__.'/../Routes/ads.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/ai-agent')
            ->group(__DIR__.'/../Routes/ai-agent.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/settings/api')
            ->group(__DIR__.'/../Routes/api-settings.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/whatsapp/inbox')
            ->group(__DIR__.'/../Routes/inbox.php');

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path').'/whatsapp/campaigns')
            ->group(__DIR__.'/../Routes/campaigns.php');

        if ($this->app->runningInConsole()) {
            $this->commands([FailStuckMessages::class, SendScheduledMessages::class, SyncAppointmentReminders::class, SyncMetaAds::class, RunCampaigns::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('whatsapp:fail-stuck-messages')->everyMinute()->withoutOverlapping();
            $schedule->command('whatsapp:send-scheduled')->everyMinute()->withoutOverlapping();
            $schedule->command('whatsapp:sync-reminders')->everyMinute()->withoutOverlapping();
            // In the background: a history load takes minutes and must not delay the commands above.
            $schedule->command('ads:sync-meta')->everyMinute()->withoutOverlapping(30)->runInBackground();
            // In the background too: each send waits for the number's throttle and must not hold the others.
            $schedule->command('whatsapp:run-campaigns')->everyMinute()->withoutOverlapping(10)->runInBackground();
        });
    }
}
