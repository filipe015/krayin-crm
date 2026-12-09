<?php

namespace Webkul\WhatsApp\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Webkul\Lead\Models\Lead;
use Webkul\WhatsApp\Jobs\SendWhatsAppMessage;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Models\TemplateVariableMap;

/**
 * What the API, the Inbox and the campaigns share to send an approved template: the values of its
 * variables from the meaning saved in the CRM, the payload the Cloud API expects and the queued
 * message (shown in the Inbox like any other).
 */
final class TemplateSending
{
    /**
     * The values of the variables from the saved meaning of the template ("Significado das variáveis").
     * Null when the template has variables and their meaning is not saved (or incomplete).
     *
     * Strict (campaigns): a variable that resolves to nothing (no appointment, empty custom field...)
     * throws instead of sending "-" to a person.
     *
     * @param  array{name: string, language: string, variables: int}  $template
     * @return list<string>|null
     *
     * @throws RuntimeException strict only, with a readable reason
     */
    public static function mappedValues(array $template, Conversation $conversation, ?Lead $lead = null, bool $strict = false): ?array
    {
        if ((int) $template['variables'] === 0) {
            return [];
        }

        $sources = TemplateVariableMap::sourcesFor($template['name'], $template['language']);

        if (count($sources) !== (int) $template['variables']) {
            return null;
        }

        $lead ??= $conversation->lead_id ? Lead::query()->with(['person:id,name', 'user:id,name'])->find($conversation->lead_id) : null;
        $appointment = $lead !== null ? TemplateVariables::nextAppointment($lead) : null;

        $values = [];

        foreach ($sources as $index => $source) {
            $value = TemplateVariables::resolve($source, $lead, $appointment, $conversation);

            if ($strict && $value === '-' && ! str_starts_with($source, 'text:')) {
                throw new RuntimeException(trans('whatsapp::app.campaigns.errors.variable_empty', ['number' => $index + 1]));
            }

            $values[] = $value;
        }

        return $values;
    }

    /**
     * @param  array{name: string, language: string}  $template
     * @param  list<string>  $values  The values for {{1}}, {{2}}, ...
     * @return array{name: string, language: string, components: list<array<string, mixed>>}
     */
    public static function payload(array $template, array $values): array
    {
        return [
            'name' => $template['name'],
            'language' => $template['language'],
            'components' => $values === [] ? [] : [[
                'type' => 'body',
                'parameters' => array_map(fn ($value) => ['type' => 'text', 'text' => $value], array_values($values)),
            ]],
        ];
    }

    /**
     * Stores the outgoing message, moves the conversation to the top of the Inbox and hands it to
     * the sending job (after the transaction, so a "sync" queue sees the row).
     *
     * @param  array<string, mixed>|null  $templatePayload  null for a free-form text
     */
    /**
     * @param  (callable(Message): void)|null  $created  runs in the same transaction, right after the message exists
     */
    public static function queue(Conversation $conversation, string $content, ?array $templatePayload, string $source, string $senderName, ?int $userId = null, ?callable $created = null): Message
    {
        $message = DB::transaction(function () use ($conversation, $content, $templatePayload, $source, $senderName, $userId, $created) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'status' => 'queued',
                'source' => $source,
                'content' => $content,
                'message_type' => $templatePayload !== null ? 'template' : 'text',
                'template_payload' => $templatePayload,
                'sent_by_user_id' => $userId,
                'sender_name' => $senderName,
            ]);

            $conversation->last_message_at = $message->created_at;
            $conversation->last_message_preview = Str::limit($content, 280, '');
            $conversation->save();

            if ($created !== null) {
                $created($message);
            }

            return $message;
        });

        SendWhatsAppMessage::dispatch($message->id);

        return $message;
    }
}
