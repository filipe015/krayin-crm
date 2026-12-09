<?php

namespace Webkul\WhatsApp\Support\Campaigns;

use Webkul\WhatsApp\Models\Campaign;
use Webkul\WhatsApp\Models\CampaignRecipient;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;

/**
 * A message received from a person takes them out of every campaign sequence; the exit text
 * ("Não quero receber"), typed or tapped by someone who got a campaign, also records a permanent opt-out.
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

        if ($exitFrom !== null) {
            OptOuts::add($phone, 'button', $exitFrom->campaign_id);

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
}
