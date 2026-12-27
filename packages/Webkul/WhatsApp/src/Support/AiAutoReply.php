<?php

namespace Webkul\WhatsApp\Support;

use Webkul\WhatsApp\Jobs\RespondWithAi;
use Webkul\WhatsApp\Models\AiAgent;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;

/**
 * Who the agent in "automatico" answers, and when it stays quiet. A conversation is answered when
 * it is one to one, on a number with the agent on, and either opened after the agent was turned on
 * or, with a list of numbers filled in, from a phone on that list. A pause (the team answered,
 * someone paused it, the agent handed it over) keeps it quiet until a person resumes it.
 */
final class AiAutoReply
{
    /** Messages sent one after the other are answered together. */
    public const WAIT_SECONDS = 8;

    /** The running agent of the conversation's number, when this conversation is one it answers. */
    public static function agent(Conversation $conversation): ?AiAgent
    {
        if ($conversation->session_id === null || preg_match('/@(g\.us|broadcast|newsletter)$/', (string) $conversation->chat_id)) {
            return null;
        }

        $agent = AiAgent::query()->where('whatsapp_session_id', $conversation->session_id)->where('mode', 'automatico')->first();

        if ($agent === null || ! $agent->hasConnection()) {
            return null;
        }

        if (filled($agent->only_numbers)) {
            return self::listed($agent->only_numbers, (string) $conversation->contact_phone) ? $agent : null;
        }

        return $agent->activated_at !== null && $conversation->created_at?->gte($agent->activated_at) ? $agent : null;
    }

    /** Called for every message a contact sends. Never throws into the webhook. */
    public static function incoming(Conversation $conversation, Message $message): void
    {
        try {
            if ($conversation->ai_paused_at === null && self::agent($conversation) !== null) {
                RespondWithAi::dispatch($message->id)->delay(now()->addSeconds(self::WAIT_SECONDS));
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /** Someone of the team took the conversation. Does nothing on numbers without the agent. */
    public static function teamAnswered(Conversation $conversation): void
    {
        try {
            if ($conversation->ai_paused_at === null && self::agent($conversation) !== null) {
                self::pause($conversation, 'team');
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public static function pause(Conversation $conversation, string $reason): void
    {
        Conversation::query()->whereKey($conversation->id)->toBase()->update(['ai_paused_at' => now(), 'ai_paused_reason' => $reason]);
    }

    public static function resume(Conversation $conversation): void
    {
        Conversation::query()->whereKey($conversation->id)->toBase()->update([
            'ai_paused_at' => null,
            'ai_paused_reason' => null,
            'ai_replies' => 0,
            'ai_after_message_id' => Message::query()->where('conversation_id', $conversation->id)->max('id'),
        ]);
    }

    /**
     * What the Inbox shows; null on conversations the agent does not answer.
     *
     * @return array{paused: bool, reason: ?string}|null
     */
    public static function state(Conversation $conversation): ?array
    {
        return self::agent($conversation) === null ? null : [
            'paused' => $conversation->ai_paused_at !== null,
            'reason' => $conversation->ai_paused_reason,
        ];
    }

    private static function listed(string $list, string $phone): bool
    {
        if ($phone === '') {
            return false;
        }

        $variants = PhoneNumberMatcher::variants($phone);

        foreach (preg_split('/[\n,;]+/', $list) as $entry) {
            $digits = (string) preg_replace('/\D/', '', $entry);

            if (strlen($digits) < 10) {
                continue;
            }

            // A Brazilian number typed without the country code.
            if (strlen($digits) <= 11 && ! str_starts_with($digits, '55')) {
                $digits = '55'.$digits;
            }

            if (array_intersect($variants, PhoneNumberMatcher::variants($digits)) !== []) {
                return true;
            }
        }

        return false;
    }
}
