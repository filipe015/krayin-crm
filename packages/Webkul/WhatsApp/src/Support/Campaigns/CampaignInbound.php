<?php

namespace Webkul\WhatsApp\Support\Campaigns;

use Webkul\WhatsApp\Models\Campaign;
use Webkul\WhatsApp\Models\CampaignRecipient;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Support\AutomationTemplate;
use Webkul\WhatsApp\Support\PhoneNumberMatcher;

/**
 * A message received from a person takes them out of every campaign sequence; the exit text
 * ("Não quero receber"), typed or tapped by someone who got a campaign or a template from an
 * automation, also records a permanent opt-out.
 */
final class CampaignInbound
{
    /**
     * Recipient statuses an opt-out replaces: whoever is or was in a sequence. "handled" and
     * "failed" keep their own story (the counters show why they left), the opt-out is still recorded.
     */
    private const OPTED_OUT_FROM = ['pending', 'active', 'done', 'replied'];

    public static function handle(Conversation $conversation, Message $message): void
    {
        if ($message->direction !== 'inbound') {
            return;
        }

        // The phone first: groups and odd numbers never reach the database.
        $phone = CampaignPhone::canonical($conversation->contact_phone);

        if ($phone === null || ! CampaignSchema::ready()) {
            return;
        }

        $at = $message->created_at ?? now();
        $text = OptOuts::normalize($message->content);

        // The exit text counts from anyone who got at least one campaign message, whatever happened
        // since (replied, handled, failed) and whatever the campaign state (canceled included).
        $exitFrom = $text === '' ? null : CampaignRecipient::query()
            ->where('phone', $phone)
            ->where('step', '>', 0)
            ->with('campaign:id,optout_text')
            ->orderByDesc('id')
            ->get()
            ->first(fn (CampaignRecipient $recipient) => OptOuts::normalize($recipient->campaign?->optout_text) === $text);

        // Whoever only got templates from the automations can leave too: the campaigns' default exit
        // text or any exit text already set on a campaign. Never from someone no automatic send reached.
        $automationExit = $exitFrom === null && $text !== '' && self::isExitText($text) && self::gotAutomationSend($phone);

        if ($exitFrom !== null || $automationExit) {
            OptOuts::add($phone, 'button', $exitFrom?->campaign_id);

            CampaignRecipient::query()
                ->where('phone', $phone)
                ->whereIn('status', self::OPTED_OUT_FROM)
                ->update(['status' => 'opted_out', 'next_send_at' => null, 'replied_at' => $at, 'updated_at' => now()]);

            return;
        }

        // Any other message: the person leaves the sequences of the campaigns already started.
        CampaignRecipient::query()
            ->where('phone', $phone)
            ->whereIn('status', ['pending', 'active', 'done'])
            ->whereIn('campaign_id', Campaign::query()->whereIn('status', ['running', 'paused', 'done'])->where('started_at', '<=', $at)->select('id'))
            ->update(['status' => 'replied', 'next_send_at' => null, 'replied_at' => $at, 'updated_at' => now()]);
    }

    private static function isExitText(string $text): bool
    {
        $texts = Campaign::query()->distinct()->pluck('optout_text')
            ->push(trans('whatsapp::app.campaigns.default_optout'))
            ->map(fn ($exit) => OptOuts::normalize($exit));

        return $texts->contains($text);
    }

    private static function gotAutomationSend(string $phone): bool
    {
        return Message::query()
            ->whereIn('conversation_id', Conversation::query()->whereIn('contact_phone', PhoneNumberMatcher::variants($phone))->select('id'))
            ->where('direction', 'outbound')
            ->where('source', AutomationTemplate::SOURCE)
            ->exists();
    }
}
