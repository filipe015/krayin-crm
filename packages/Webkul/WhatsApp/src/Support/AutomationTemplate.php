<?php

namespace Webkul\WhatsApp\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;
use Webkul\Lead\Models\Lead;
use Webkul\WhatsApp\Http\Controllers\CloudTemplateController;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Models\TemplateVariableMap;
use Webkul\WhatsApp\Support\Campaigns\CampaignPhone;
use Webkul\WhatsApp\Support\Campaigns\CampaignRunner;
use Webkul\WhatsApp\Support\Campaigns\OptOuts;

/**
 * The "Enviar modelo de WhatsApp ao lead" action of the automations (Configurações → Automação):
 * an approved template on an official number, with the variables from the meaning saved in the CRM.
 * The Automations package only reaches this class by name (class_exists), like AgentNotifier.
 *
 * Same path as the API's first contact (ConversationApiController::sendTemplateToLead): the lead's
 * conversation on the number (opened when there is none) and a queued message shown in the Inbox.
 * Safety: opt-out (the lead's phone and the conversation's), a daily cap of automatic templates per
 * phone (AUTOMATIONS_WHATSAPP_DAILY_PER_LEAD), a lock per phone between the checks and the queue, and
 * strict variables.
 */
final class AutomationTemplate
{
    /** whatsapp_messages.source of what an automation sends (string(20)). */
    public const SOURCE = 'automation';

    /**
     * What happened, for the automation's history: status ok|skipped|failed, a reason (the key of
     * the text in automations::app.engine.whatsapp_*) and the values of that text.
     *
     * @param  array{template?: string, language?: string, session_id?: int|null}  $action
     * @return array{status: string, reason: string, replace: array<string, string|int>}
     */
    public static function send(Lead $lead, array $action, string $ruleName, bool $dry): array
    {
        $session = self::session($action['session_id'] ?? null);

        if ($session === null) {
            return self::result('failed', 'no_number');
        }

        if ($session->status !== 'WORKING') {
            return self::result('failed', 'offline', ['number' => (string) $session->name]);
        }

        $lead->loadMissing(['person', 'user:id,name']);
        $phone = LeadConversation::phoneOf($lead);

        if ($phone === null) {
            return self::result('failed', 'no_phone');
        }

        if ($dry) {
            return self::attempt($lead, $session, $phone, $action, $ruleName, true);
        }

        // Two workers on the same phone at once (duplicated leads, two rules on the same event): one
        // checks and queues at a time, the other waits its turn (up to 10 s) and then sees that send in
        // the daily cap; only a lock still held after that gives up.
        try {
            return Cache::lock('automations.whatsapp.'.(CampaignPhone::canonical($phone) ?? $phone), 60)
                ->block(10, fn () => self::attempt($lead, $session, $phone, $action, $ruleName, false));
        } catch (LockTimeoutException) {
            return self::result('skipped', 'busy');
        }
    }

    /**
     * The checks and the send itself (live: inside the phone's lock).
     *
     * @param  array{template?: string, language?: string, session_id?: int|null}  $action
     * @return array{status: string, reason: string, replace: array<string, string|int>}
     */
    private static function attempt(Lead $lead, Session $session, string $phone, array $action, string $ruleName, bool $dry): array
    {
        if (OptOuts::has($phone)) {
            return self::result('skipped', 'opted_out');
        }

        $cap = (int) config('automations.whatsapp_daily_per_lead', 2);

        if ($cap > 0 && self::sentToday($lead, $phone) >= $cap) {
            return self::result('skipped', 'daily_limit', ['max' => $cap]);
        }

        $name = (string) ($action['template'] ?? '');
        $language = (string) ($action['language'] ?? '');

        try {
            $template = collect(CloudTemplateController::approved($session))
                ->first(fn ($item) => $item['name'] === $name && $item['language'] === $language);
        } catch (Throwable $exception) {
            return self::result('failed', 'meta_error', ['error' => mb_substr($exception->getMessage(), 0, 200)]);
        }

        if ($template === null || ! $template['supported']) {
            return self::result('failed', 'template_unavailable', ['template' => $name]);
        }

        $replace = ['template' => $name, 'number' => (string) $session->name];

        if ($dry) {
            // Nothing is created: the values come from a conversation that only exists in memory.
            $probe = Conversation::query()->where('session_id', $session->id)->where('lead_id', $lead->id)->orderByDesc('id')->first()
                ?? new Conversation(['session_id' => $session->id, 'lead_id' => $lead->id, 'contact_phone' => $phone, 'contact_name' => $lead->person?->name]);

            // The send would go to the existing conversation's phone, which may not be the lead's.
            if ($probe->exists && OptOuts::has($probe->contact_phone)) {
                return self::result('skipped', 'opted_out');
            }

            $values = self::values($template, $probe, $lead);

            return is_string($values)
                ? self::result('failed', 'variables', ['error' => $values])
                : self::result('ok', 'would_send', $replace + ['text' => self::preview($template, $values)]);
        }

        $conversation = LeadConversation::for($lead, $session);

        if ($conversation === null) {
            return self::result('failed', 'no_phone');
        }

        // Never a group or a broadcast list (an existing chat linked to the lead).
        if (preg_match('/@(g\.us|broadcast|newsletter)$/', (string) $conversation->chat_id)) {
            return self::result('failed', 'not_direct');
        }

        // A conversation opened by this very send must not outlive a refusal: an empty chat would be left in the Inbox.
        $created = $conversation->wasRecentlyCreated;

        // The template goes to the conversation's phone (an existing chat linked to the lead may have another one).
        if (OptOuts::has($conversation->contact_phone)) {
            if ($created) {
                $conversation->delete();
            }

            return self::result('skipped', 'opted_out');
        }

        $values = self::values($template, $conversation, $lead);

        if (is_string($values)) {
            if ($created) {
                $conversation->delete();
            }

            return self::result('failed', 'variables', ['error' => $values]);
        }

        $content = CloudTemplateController::render($template['body'], $values);

        TemplateSending::queue(
            $conversation,
            $content,
            TemplateSending::payload($template, $values),
            self::SOURCE,
            mb_substr(trans('automations::app.engine.whatsapp_sender', ['rule' => $ruleName]), 0, 255),
        );

        return self::result('ok', 'sent', $replace + ['text' => self::preview($template, $values)]);
    }

    /**
     * Whether the lead wrote on WhatsApp after $since (strictly): its own conversations or a chat
     * with its phone that nobody linked, on any number. Groups and broadcasts do not count.
     */
    public static function repliedSince(Lead $lead, CarbonInterface $since): bool
    {
        $lead->loadMissing('person');
        $phone = LeadConversation::phoneOf($lead);

        return Conversation::query()
            ->where(fn ($query) => $query->where('lead_id', $lead->id)->when($phone !== null, fn ($inner) => $inner->orWhereIn('contact_phone', PhoneNumberMatcher::variants($phone))))
            ->where(fn ($query) => $query->whereNull('chat_id')->orWhere(fn ($inner) => $inner->where('chat_id', 'not like', '%@g.us')->where('chat_id', 'not like', '%@broadcast')->where('chat_id', 'not like', '%@newsletter')))
            ->where('last_inbound_at', '>', $since)
            ->exists();
    }

    /**
     * For the automation screen: the official numbers and their approved templates. A number whose
     * templates the Meta could not list comes with an error instead (the page never breaks).
     *
     * @return list<array{id: int, name: string, status: string, error: string|null, templates: list<array{name: string, language: string, body: string, variables: int, mapped: bool}>}>
     */
    public static function options(): array
    {
        return Session::query()->where('channel', 'cloud')->orderBy('id')->get()->map(function (Session $session) {
            $templates = [];
            $error = null;

            try {
                $templates = collect(CloudTemplateController::approved($session))
                    ->where('supported', true)
                    ->map(fn ($template) => [
                        'name' => $template['name'],
                        'language' => $template['language'],
                        'body' => $template['body'],
                        'variables' => (int) $template['variables'],
                        'mapped' => (int) $template['variables'] === 0 || count(TemplateVariableMap::sourcesFor($template['name'], $template['language'])) === (int) $template['variables'],
                    ])
                    ->values()
                    ->all();
            } catch (Throwable $exception) {
                $error = mb_substr($exception->getMessage(), 0, 200);
            }

            return ['id' => (int) $session->id, 'name' => (string) $session->name, 'status' => (string) $session->status, 'error' => $error, 'templates' => $templates];
        })->values()->all();
    }

    /**
     * The session of an action: the chosen official number, or the first one when none was chosen.
     */
    public static function session(mixed $id): ?Session
    {
        return Session::query()
            ->where('channel', 'cloud')
            ->when(filled($id), fn ($query) => $query->whereKey((int) $id))
            ->orderBy('id')
            ->first();
    }

    /**
     * Automatic templates (automations, campaigns, API, follow-ups: CampaignRunner::AUTOMATIC_SOURCES)
     * sent in the last 24 hours to this lead's conversations or to any chat with its phone (duplicated
     * leads share the cap). Failed ones do not count.
     */
    private static function sentToday(Lead $lead, string $phone): int
    {
        return Message::query()
            ->whereIn('conversation_id', Conversation::query()->where(fn ($query) => $query->where('lead_id', $lead->id)->orWhereIn('contact_phone', PhoneNumberMatcher::variants($phone)))->select('id'))
            ->where('direction', 'outbound')
            ->where('message_type', 'template')
            ->whereIn('source', CampaignRunner::AUTOMATIC_SOURCES)
            ->where('status', '!=', 'failed')
            ->where('created_at', '>', now()->subDay())
            ->count();
    }

    /**
     * The values of the variables (strict: nothing empty goes to a person), or why there are none.
     *
     * @param  array{name: string, language: string, variables: int}  $template
     * @return list<string>|string
     */
    private static function values(array $template, Conversation $conversation, Lead $lead): array|string
    {
        try {
            $values = TemplateSending::mappedValues($template, $conversation, $lead, strict: true);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        if ($values === null) {
            return trans('automations::app.engine.whatsapp_no_meaning', ['count' => $template['variables']]);
        }

        if (in_array('', array_map(fn ($value) => trim((string) $value), $values), true)) {
            return trans('automations::app.engine.whatsapp_empty_value');
        }

        return $values;
    }

    /**
     * @param  list<string>  $values
     */
    private static function preview(array $template, array $values): string
    {
        return mb_strimwidth(CloudTemplateController::render($template['body'], $values), 0, 160, '…');
    }

    /**
     * @param  array<string, string|int>  $replace
     * @return array{status: string, reason: string, replace: array<string, string|int>}
     */
    private static function result(string $status, string $reason, array $replace = []): array
    {
        return ['status' => $status, 'reason' => $reason, 'replace' => $replace];
    }
}
