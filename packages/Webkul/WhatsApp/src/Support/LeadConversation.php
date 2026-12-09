<?php

namespace Webkul\WhatsApp\Support;

use Webkul\Lead\Models\Lead;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Session;

/**
 * The conversation a message to a lead goes through on a given number: the lead's own, a chat
 * with the lead's phone that nobody linked yet, or a new one (an approved template may open a
 * conversation that the customer never started).
 */
final class LeadConversation
{
    /**
     * Null when the lead has no phone to talk to.
     */
    public static function for(Lead $lead, Session $session): ?Conversation
    {
        $existing = Conversation::query()->where('session_id', $session->id)->where('lead_id', $lead->id)->orderByDesc('id')->first();

        if ($existing !== null && filled($existing->contact_phone)) {
            return $existing;
        }

        $phone = self::phoneOf($lead);

        if ($phone === null) {
            return null;
        }

        $unlinked = Conversation::query()
            ->where('session_id', $session->id)
            ->whereNull('lead_id')
            ->whereIn('contact_phone', PhoneNumberMatcher::variants($phone))
            ->orderByDesc('last_message_at')
            ->first();

        if ($unlinked !== null) {
            $unlinked->lead_id = $lead->id;
            $unlinked->save();

            return $unlinked;
        }

        return Conversation::query()->firstOrCreate(
            ['session_id' => $session->id, 'chat_id' => $phone.'@c.us'],
            [
                'canal_origem' => $session->channel,
                'contact_phone' => $phone,
                'contact_name' => $lead->person?->name,
                'lead_id' => $lead->id,
                'assigned_user_id' => $lead->user_id,
                'status' => 'open',
            ],
        );
    }

    /**
     * First contact number of the lead's person, digits only and with the Brazilian country code.
     */
    public static function phoneOf(Lead $lead): ?string
    {
        $numbers = $lead->person?->contact_numbers;
        $first = is_array($numbers) ? ($numbers[0]['value'] ?? null) : null;
        $digits = preg_replace('/\D/', '', (string) $first);

        if ($digits === '') {
            return null;
        }

        // DDD + number (10 or 11 digits) always gets the country code, even when the DDD itself is 55.
        return str_starts_with($digits, '55') && ! in_array(strlen($digits), [10, 11], true) ? $digits : '55'.$digits;
    }
}
