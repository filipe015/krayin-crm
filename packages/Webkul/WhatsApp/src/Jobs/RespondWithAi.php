<?php

namespace Webkul\WhatsApp\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Webkul\WhatsApp\Models\AiAgent;
use Webkul\WhatsApp\Models\AiAgentRun;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Support\AgentNotifier;
use Webkul\WhatsApp\Support\AiAgentClient;
use Webkul\WhatsApp\Support\AiAutoReply;
use Webkul\WhatsApp\Support\TemplateSending;

class RespondWithAi implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** A second attempt could answer the customer twice. */
    public int $tries = 1;

    public int $timeout = 60;

    /** Kinds the agent cannot read: a person takes them. */
    private const UNREADABLE = ['image', 'audio', 'video', 'document', 'location', 'contact'];

    private const HISTORY = 20;

    /** Older unanswered messages are context, not something to answer now. */
    private const PENDING_MINUTES = 10;

    public function __construct(public int $messageId) {}

    public function handle(AgentNotifier $notifier): void
    {
        $message = Message::query()->with('conversation.session')->find($this->messageId);

        if ($message === null || ! $this->stillWaiting($message)) {
            return;
        }

        $conversation = $message->conversation;
        $agent = AiAutoReply::agent($conversation);

        if ($agent === null || AiAgentRun::query()->where('message_id', $message->id)->exists()) {
            return;
        }

        if ((int) $conversation->ai_replies >= $agent->max_replies) {
            $this->handOver($notifier, $conversation, 'limit');

            return;
        }

        [$text, $history, $unreadable] = $this->read($message);

        if ($unreadable) {
            $this->handOver($notifier, $conversation, 'media');

            return;
        }

        if ($text === '') {
            return;
        }

        $run = AiAgentClient::decide($agent, $text, $history, AiAgentClient::ddd($conversation->contact_phone));

        $agent->runs()->create(['question' => mb_substr($text, 0, 1000), 'conversation_id' => $conversation->id, 'message_id' => $message->id] + $run);

        // The call takes seconds: the customer may have written again, or a person stepped in.
        if (! $this->stillWaiting($message->fresh('conversation.session')) || AiAutoReply::agent($conversation->fresh()) === null) {
            return;
        }

        if ($run['error'] !== null) {
            $this->handOver($notifier, $conversation, 'error');

            return;
        }

        if ($run['action'] !== 'silencio' && filled($run['answer'])) {
            $this->send($agent, $conversation, $run['answer']);
        }

        if ($run['action'] === 'humano') {
            $this->handOver($notifier, $conversation, 'human');
        }
    }

    /** Still the last thing the contact wrote, and nobody paused the conversation. */
    private function stillWaiting(Message $message): bool
    {
        return $message->conversation->ai_paused_at === null
            && ! Message::query()->where('conversation_id', $message->conversation_id)->where('direction', 'inbound')->where('id', '>', $message->id)->exists();
    }

    private function send(AiAgent $agent, Conversation $conversation, string $answer): void
    {
        TemplateSending::queue($conversation->fresh(), $answer, null, 'ai', filled($agent->name) ? $agent->name : 'Assistente');

        Conversation::query()->whereKey($conversation->id)->toBase()->increment('ai_replies');
    }

    private function handOver(AgentNotifier $notifier, Conversation $conversation, string $reason): void
    {
        AiAutoReply::pause($conversation, $reason);

        $notifier->aiHandOver($conversation, trans('whatsapp::app.ai_agent.reasons.'.$reason));
    }

    /**
     * What the contact sent since the last answer, and the conversation before that.
     *
     * @return array{0: string, 1: list<array{role: string, text: string}>, 2: bool}
     */
    private function read(Message $message): array
    {
        $messages = Message::query()
            ->where('conversation_id', $message->conversation_id)
            ->where('id', '<=', $message->id)
            ->whereNotIn('status', ['scheduled', 'failed'])
            ->orderByDesc('id')
            ->limit(self::HISTORY + 10)
            ->get(['id', 'direction', 'content', 'message_type', 'created_at']);

        $after = (int) $message->conversation->ai_after_message_id;
        $since = now()->subMinutes(self::PENDING_MINUTES);

        $pending = $messages->takeWhile(fn (Message $item) => $item->direction === 'inbound'
            && $item->id > $after
            && ($item->id === $message->id || $item->created_at->gte($since)))->reverse();

        $history = $messages->slice($pending->count())
            ->filter(fn (Message $item) => filled($item->content))
            ->take(self::HISTORY)
            ->reverse()
            ->map(fn (Message $item) => ['role' => $item->direction === 'inbound' ? 'cliente' : 'agente', 'text' => mb_substr($item->content, 0, 2000)])
            ->values()
            ->all();

        return [
            mb_substr(trim($pending->pluck('content')->filter()->implode("\n")), 0, 2000),
            $history,
            $pending->contains(fn (Message $item) => in_array($item->message_type, self::UNREADABLE, true)),
        ];
    }
}
