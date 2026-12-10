<?php

namespace Webkul\WhatsApp\Support\Campaigns;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Lead\Models\Lead;
use Webkul\WhatsApp\Http\Controllers\CloudTemplateController;
use Webkul\WhatsApp\Models\Campaign;
use Webkul\WhatsApp\Models\CampaignRecipient;
use Webkul\WhatsApp\Models\CampaignSend;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Support\AutomationTemplate;
use Webkul\WhatsApp\Support\LeadConversation;
use Webkul\WhatsApp\Support\PhoneNumberMatcher;
use Webkul\WhatsApp\Support\TemplateSending;

/**
 * One pass of the campaign engine (whatsapp:run-campaigns, every minute). Releases a few sends per
 * pass, follow-ups first, inside each campaign's window and under each number's daily cap (rolling
 * 24 h, all campaigns of the number together). The message is only created when it is sent.
 */
final class CampaignRunner
{
    public const PER_RUN = 10;

    /**
     * 3 failures among the last 20 sends of a campaign pause it.
     */
    public const FAILURE_WINDOW = 20;

    public const FAILURE_LIMIT = 3;

    /**
     * Outgoing messages that were not written by a person: they never mean "the team took over".
     */
    public const AUTOMATIC_SOURCES = [Campaign::SOURCE, 'followup', 'api', AutomationTemplate::SOURCE];

    /**
     * @var array<int, int> session id => sends in the last 24 h
     */
    private array $sentToday = [];

    /**
     * @var array<int, int> session id => daily cap of the number (the lowest among its running campaigns)
     */
    private array $caps = [];

    /**
     * @return int messages released in this pass
     */
    public function run(): int
    {
        if (! CampaignSchema::ready()) {
            return 0;
        }

        $this->reconcile();

        $running = Campaign::query()->with('session')->where('status', 'running')->get();

        // Several campaigns on one number: the most careful cap wins.
        $this->caps = $running->groupBy('session_id')->map(fn (Collection $group) => (int) $group->min('daily_cap'))->all();

        $campaigns = $running->filter(fn (Campaign $campaign) => $this->canSendNow($campaign))->keyBy('id');

        $released = 0;

        if ($campaigns->isNotEmpty()) {
            // Due follow-ups first, then the first messages.
            foreach (['followups', 'firsts'] as $kind) {
                $released += $this->release($campaigns, $kind, self::PER_RUN - $released);

                if ($released >= self::PER_RUN) {
                    break;
                }
            }
        }

        $this->reconcile();

        return $released;
    }

    /**
     * @param  Collection<int, Campaign>  $campaigns
     */
    private function release(Collection $campaigns, string $kind, int $budget): int
    {
        $released = 0;
        $tried = [0];

        // People leaving the sequence (replied, opted out...) do not use the budget, but a pass stays short.
        while ($released < $budget && count($tried) <= self::PER_RUN * 20) {
            $open = $campaigns->filter(fn (Campaign $campaign) => $campaign->status === 'running' && $this->capLeft($campaign) > 0);

            if ($open->isEmpty()) {
                break;
            }

            $query = CampaignRecipient::query()
                ->whereIn('campaign_id', $open->keys())
                ->whereNotIn('id', $tried);

            $kind === 'followups'
                ? $query->where('status', 'active')->whereNotNull('next_send_at')->where('next_send_at', '<=', now())->orderBy('next_send_at')
                : $query->where('status', 'pending')->where('step', 0)->orderBy('id');

            $recipient = $query->orderBy('id')->first();

            if ($recipient === null) {
                break;
            }

            $tried[] = $recipient->id;
            $campaign = $campaigns->get($recipient->campaign_id);

            if ($this->send($campaign, $recipient)) {
                $released++;
                $this->sentToday[$campaign->session_id] = ($this->sentToday[$campaign->session_id] ?? 0) + 1;
            }

            if ($this->shouldPause($campaign)) {
                $this->pause($campaign);
            }
        }

        return $released;
    }

    /**
     * Sends the next step to a recipient, after checking again that it should still get it.
     *
     * @return bool whether a message went out (and used the daily cap)
     */
    private function send(Campaign $campaign, CampaignRecipient $recipient): bool
    {
        // Paused or canceled from the screen during this pass, or the window closed meanwhile.
        $campaign->status = (string) Campaign::query()->whereKey($campaign->id)->value('status');

        if ($campaign->status !== 'running' || ! self::insideWindow($campaign)) {
            return false;
        }

        $lead = $recipient->lead_id ? Lead::query()->with(['person', 'user:id,name'])->find($recipient->lead_id) : null;

        if ($exit = $this->exitReason($campaign, $recipient, $lead)) {
            $this->leave($recipient, $exit['status'], $exit['at'] ?? null, $exit['error'] ?? null);

            return false;
        }

        $steps = $campaign->stepList();
        $index = $recipient->step;

        if (! isset($steps[$index])) {
            $this->leave($recipient, 'done');

            return false;
        }

        // Atomic claim: only one pass gets to move this recipient to the next step, only while the
        // campaign is running (a pause or cancel waits for the claim, or the claim sees it), and the
        // unique (recipient, step) row makes a second send of the same step impossible.
        try {
            $claimed = DB::transaction(function () use ($campaign, $recipient, $index) {
                if (Campaign::query()->whereKey($campaign->id)->where('status', 'running')->lockForUpdate()->value('id') === null) {
                    return null;
                }

                $updated = CampaignRecipient::query()
                    ->whereKey($recipient->id)
                    ->whereIn('status', CampaignRecipient::IN_SEQUENCE)
                    ->where('step', $index)
                    ->update(['step' => $index + 1, 'status' => 'active', 'next_send_at' => null, 'updated_at' => now()]);

                if ($updated !== 1) {
                    return null;
                }

                return CampaignSend::query()->create(['recipient_id' => $recipient->id, 'step' => $index + 1]);
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        if ($claimed === null) {
            return false;
        }

        // From here on the recipient is claimed: whatever goes wrong must end its sequence, never
        // leave it "active" without a next send. A claim without a message counts as a failure
        // for the automatic pause and does not use the daily cap.
        try {
            return $this->deliver($campaign, $recipient->refresh(), $claimed, $lead, $steps, $index);
        } catch (\Throwable $exception) {
            report($exception);

            $this->fail($recipient, trans('whatsapp::app.campaigns.errors.unexpected', ['error' => Str::limit($exception->getMessage(), 200)]));

            return false;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private function deliver(Campaign $campaign, CampaignRecipient $recipient, CampaignSend $claimed, ?Lead $lead, array $steps, int $index): bool
    {
        if ($lead === null) {
            $this->fail($recipient, trans('whatsapp::app.campaigns.errors.lead_missing'));

            return false;
        }

        $conversation = LeadConversation::for($lead, $campaign->session);

        if ($conversation === null) {
            $this->fail($recipient, trans('whatsapp::app.campaigns.errors.no_phone'));

            return false;
        }

        // An empty chat opened only for this send would stay in the Inbox.
        $discard = function () use ($conversation) {
            if ($conversation->wasRecentlyCreated) {
                $conversation->delete();
            }
        };

        // The lead's chat may be on another phone than the one chosen (and checked) for the
        // audience: opt-out and replies are tracked by that phone, so nothing goes elsewhere.
        if (CampaignPhone::canonical($conversation->contact_phone) !== $recipient->phone) {
            $discard();
            $this->fail($recipient, trans('whatsapp::app.campaigns.errors.phone_mismatch', ['phone' => (string) $conversation->contact_phone]));

            return false;
        }

        $step = $steps[$index];

        try {
            $values = TemplateSending::mappedValues($step, $conversation, $lead, strict: true);

            if ($values === null) {
                throw new \RuntimeException(trans('whatsapp::app.campaigns.errors.variables_missing'));
            }
        } catch (\RuntimeException $exception) {
            $discard();
            $this->fail($recipient, $exception->getMessage());

            return false;
        }

        $next = $steps[$index + 1] ?? null;

        $recipient->conversation_id = $conversation->id;
        $recipient->status = $next !== null ? 'active' : 'done';
        $recipient->next_send_at = $next !== null ? now()->addDays(max(1, (int) ($next['delay_days'] ?? 1))) : null;
        $recipient->save();

        $message = TemplateSending::queue(
            $conversation,
            CloudTemplateController::render((string) $step['body'], $values),
            TemplateSending::payload($step, $values),
            Campaign::SOURCE,
            trans('whatsapp::app.campaigns.sender', ['name' => $campaign->name]),
            // The send row points at its message from the moment the message exists.
            created: fn (Message $message) => CampaignSend::query()->whereKey($claimed->id)->update(['message_id' => $message->id]),
        );

        // With a "sync" queue the job already ran: a refused send ends the sequence right now.
        $message->refresh();

        if ($message->status === 'failed') {
            $this->fail($recipient, (string) $message->error);
        }

        return true;
    }

    /**
     * Why the recipient must leave the sequence before this send, if it must.
     *
     * @return array{status: string, at?: Carbon, error?: string}|null
     */
    private function exitReason(Campaign $campaign, CampaignRecipient $recipient, ?Lead $lead): ?array
    {
        if (OptOuts::has($recipient->phone)) {
            return ['status' => 'opted_out'];
        }

        // The chats of the phone, and the one the campaign already wrote in.
        $conversationIds = Conversation::query()
            ->whereIn('contact_phone', PhoneNumberMatcher::variants($recipient->phone))
            ->when($recipient->conversation_id, fn ($query) => $query->orWhere('id', $recipient->conversation_id))
            ->pluck('id');

        // Anything the person wrote since the campaign started (even before the first message).
        $inbound = $conversationIds->isEmpty() ? null : Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('direction', 'inbound')
            ->where('created_at', '>=', $campaign->started_at ?? now())
            ->min('created_at');

        if ($inbound !== null) {
            return ['status' => 'replied', 'at' => Carbon::parse($inbound)];
        }

        if ($recipient->step > 0 && $conversationIds->isNotEmpty()) {
            $firstSentAt = Message::query()
                ->whereIn('id', CampaignSend::query()->where('recipient_id', $recipient->id)->whereNotNull('message_id')->select('message_id'))
                ->min('created_at');

            // Someone of the team wrote to the person (Inbox, the phone itself) after the campaign did.
            $manual = $firstSentAt !== null && Message::query()
                ->whereIn('conversation_id', $conversationIds)
                ->where('direction', 'outbound')
                ->where('created_at', '>', $firstSentAt)
                ->whereNotIn('status', ['scheduled', 'failed'])
                ->where(fn ($query) => $query->whereNull('source')->orWhereNotIn('source', self::AUTOMATIC_SOURCES))
                ->exists();

            if ($manual) {
                return ['status' => 'handled'];
            }
        }

        // The card itself moved since the audience was built (reopened, worked on, won...).
        if ($lead !== null && $recipient->stage_id !== null && (int) $lead->lead_pipeline_stage_id !== (int) $recipient->stage_id) {
            return ['status' => 'handled', 'error' => trans('whatsapp::app.campaigns.errors.card_moved')];
        }

        // Another deal of the person that is open or won, whenever it was created.
        if ($campaign->exclude_active && $recipient->person_id) {
            $otherDeal = Audience::activeLeads()
                ->where('leads.person_id', $recipient->person_id)
                ->where('leads.id', '!=', (int) $recipient->lead_id)
                ->exists();

            if ($otherDeal) {
                return ['status' => 'handled', 'error' => trans('whatsapp::app.campaigns.errors.new_deal')];
            }
        }

        return null;
    }

    private function canSendNow(Campaign $campaign): bool
    {
        $session = $campaign->session;

        if ($session === null || $session->channel !== 'cloud' || $session->status !== 'WORKING') {
            return false;
        }

        return self::insideWindow($campaign);
    }

    public static function insideWindow(Campaign $campaign, ?Carbon $at = null): bool
    {
        $now = ($at ?? now())->copy()->setTimezone(config('app.timezone'))->format('H:i');
        $start = (string) $campaign->window_start;
        $end = (string) $campaign->window_end;

        // A window that crosses midnight (22:00 to 06:00) is also accepted.
        return $start <= $end ? ($now >= $start && $now < $end) : ($now >= $start || $now < $end);
    }

    private function capLeft(Campaign $campaign): int
    {
        $sessionId = (int) $campaign->session_id;

        $this->sentToday[$sessionId] ??= self::sentInLastDay($sessionId);

        return ($this->caps[$sessionId] ?? (int) $campaign->daily_cap) - $this->sentToday[$sessionId];
    }

    /**
     * Campaign messages of a number in the last 24 hours, all campaigns together.
     */
    public static function sentInLastDay(int $sessionId): int
    {
        return CampaignSend::query()
            ->join('whatsapp_campaign_recipients as r', 'r.id', '=', 'whatsapp_campaign_sends.recipient_id')
            ->join('whatsapp_campaigns as c', 'c.id', '=', 'r.campaign_id')
            ->where('c.session_id', $sessionId)
            // Only what really went out: a claim that failed before the message does not count.
            ->whereNotNull('whatsapp_campaign_sends.message_id')
            ->where('whatsapp_campaign_sends.created_at', '>', now()->subDay())
            ->count();
    }

    private function leave(CampaignRecipient $recipient, string $status, ?Carbon $at = null, ?string $error = null): void
    {
        $changes = ['status' => $status, 'next_send_at' => null, 'updated_at' => now()];

        if ($status === 'replied') {
            $changes['replied_at'] = $at ?? now();
        }

        if ($error !== null) {
            $changes['error'] = Str::limit($error, 300, '');
        }

        CampaignRecipient::query()->whereKey($recipient->id)->whereIn('status', CampaignRecipient::IN_SEQUENCE)->update($changes);
    }

    private function fail(CampaignRecipient|int $recipient, string $error): void
    {
        CampaignRecipient::query()
            ->whereKey($recipient instanceof CampaignRecipient ? $recipient->id : $recipient)
            ->whereIn('status', ['pending', 'active', 'done'])
            ->update(['status' => 'failed', 'next_send_at' => null, 'error' => Str::limit($error ?: trans('whatsapp::app.campaigns.errors.send_failed'), 300, ''), 'updated_at' => now()]);
    }

    /**
     * 3 failures among the last 20 sends (since the start or the last resume). A claim that ended
     * without a message (variable without value, phone mismatch, unexpected error) is a failure too.
     */
    private function shouldPause(Campaign $campaign): bool
    {
        if ($campaign->status !== 'running') {
            return false;
        }

        $since = $campaign->resumed_at ?? $campaign->started_at;

        $recent = CampaignSend::query()
            ->join('whatsapp_campaign_recipients as r', 'r.id', '=', 'whatsapp_campaign_sends.recipient_id')
            ->leftJoin('whatsapp_messages as m', 'm.id', '=', 'whatsapp_campaign_sends.message_id')
            ->where('r.campaign_id', $campaign->id)
            ->when($since !== null, fn ($query) => $query->where('whatsapp_campaign_sends.created_at', '>=', $since))
            ->orderByDesc('whatsapp_campaign_sends.id')
            ->limit(self::FAILURE_WINDOW)
            ->get(['whatsapp_campaign_sends.message_id', 'm.status']);

        return $recent->filter(fn ($row) => $row->message_id === null || $row->status === 'failed')->count() >= self::FAILURE_LIMIT;
    }

    /**
     * Only a running campaign is paused: a cancel from the screen is never overwritten.
     */
    private function pause(Campaign $campaign): void
    {
        Campaign::query()->whereKey($campaign->id)->where('status', 'running')->update([
            'status' => 'paused',
            'pause_reason' => trans('whatsapp::app.campaigns.auto_paused', ['failed' => self::FAILURE_LIMIT, 'total' => self::FAILURE_WINDOW]),
            'updated_at' => now(),
        ]);

        $campaign->status = (string) Campaign::query()->whereKey($campaign->id)->value('status');
    }

    /**
     * Brings the recipients in line with what happened to their messages (the status webhook may
     * fail a message minutes later), pauses campaigns that fail too much and finishes the ones
     * with nobody left in the sequence.
     */
    private function reconcile(): void
    {
        $failed = CampaignRecipient::query()
            ->whereIn('whatsapp_campaign_recipients.status', ['active', 'done'])
            ->whereIn('campaign_id', Campaign::query()->whereIn('status', ['running', 'paused', 'done', 'canceled'])->select('id'))
            ->join('whatsapp_campaign_sends as s', 's.recipient_id', '=', 'whatsapp_campaign_recipients.id')
            // A failure arrives within minutes or hours: older sends are not looked at every minute.
            ->where('s.created_at', '>=', now()->subDays(3))
            ->join('whatsapp_messages as m', 'm.id', '=', 's.message_id')
            ->where('m.status', 'failed')
            ->get(['whatsapp_campaign_recipients.id', 'm.error']);

        foreach ($failed as $row) {
            $this->fail((int) $row->id, (string) $row->error);
        }

        foreach (Campaign::query()->where('status', 'running')->get() as $campaign) {
            if ($this->shouldPause($campaign)) {
                $this->pause($campaign);

                continue;
            }

            $left = CampaignRecipient::query()->where('campaign_id', $campaign->id)->whereIn('status', CampaignRecipient::IN_SEQUENCE)->exists();

            if (! $left) {
                Campaign::query()->whereKey($campaign->id)->where('status', 'running')->update(['status' => 'done', 'finished_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
