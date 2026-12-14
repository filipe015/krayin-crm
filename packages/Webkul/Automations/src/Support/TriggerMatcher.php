<?php

namespace Webkul\Automations\Support;

use Illuminate\Support\Str;
use Webkul\Automations\Models\AutomationRule;

/**
 * Whether an event is the one a rule waits for ("Quando…"). Only ids from the event itself are
 * compared; everything about the lead's current state belongs to the conditions ("Se…").
 *
 * Event contexts:
 *  - stage_entered:    pipeline_id, stage_id, from_stage_id
 *  - lead_created:     source_id, type_id
 *  - tag_added:        tag_id
 *  - activity_created: activity_id, activity_type
 *  - lead_message:     message_id, text (text or caption, may be empty), excerpt (one short line)
 */
final class TriggerMatcher
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function matches(AutomationRule $rule, string $trigger, array $context): bool
    {
        if ($rule->trigger_type !== $trigger) {
            return false;
        }

        $config = (array) $rule->trigger_config;

        return match ($trigger) {
            AutomationRule::TRIGGER_STAGE_ENTERED => self::same($config['stage_id'] ?? null, $context['stage_id'] ?? null)
                && self::optional($config['from_stage_id'] ?? null, $context['from_stage_id'] ?? null),
            AutomationRule::TRIGGER_LEAD_CREATED => self::optional($config['source_id'] ?? null, $context['source_id'] ?? null)
                && self::optional($config['type_id'] ?? null, $context['type_id'] ?? null),
            AutomationRule::TRIGGER_TAG_ADDED => self::same($config['tag_id'] ?? null, $context['tag_id'] ?? null),
            AutomationRule::TRIGGER_ACTIVITY_CREATED => self::optionalText($config['activity_type'] ?? null, $context['activity_type'] ?? null),
            AutomationRule::TRIGGER_LEAD_MESSAGE => self::containsAny((string) ($config['keywords'] ?? ''), (string) ($context['text'] ?? '')),
            default => false,
        };
    }

    /**
     * "Mensagem do lead no WhatsApp": no words = any message; otherwise one of them appears in the text
     * (or caption) from the start of a word, ignoring case and accents: "horário" matches "horários",
     * "marcar" does not match "desmarcar". A message without text (audio, sticker…) never matches a
     * list of words, and neither does a list whose words have no letter or digit left (emoji only, an
     * alphabet that does not become Latin), which the validator refuses anyway.
     */
    public static function containsAny(string $keywords, string $text): bool
    {
        $words = self::keywords($keywords);

        if ($words === []) {
            return trim(str_replace(',', '', $keywords)) === '';
        }

        $text = self::normalize($text);

        if ($text === '') {
            return false;
        }

        foreach ($words as $word) {
            if (preg_match('/(?<![a-z0-9])'.preg_quote($word, '/').'/', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words / expressions of the filter, normalized, without repeated ones nor ones with no letter
     * or digit left after normalizing.
     *
     * @return list<string>
     */
    public static function keywords(string $keywords): array
    {
        return array_values(array_unique(array_filter(array_map(self::normalize(...), explode(',', $keywords)), self::usable(...))));
    }

    /** A word that still has a letter or digit once normalized (emoji alone, for instance, does not). */
    public static function usable(string $normalized): bool
    {
        return (bool) preg_match('/[a-z0-9]/', $normalized);
    }

    /**
     * At most one run per lead and rule in this many minutes: 1 to 1440, 60 when not set. 0 (no window)
     * only for the other triggers.
     */
    public static function windowMinutes(AutomationRule $rule): int
    {
        if ($rule->trigger_type !== AutomationRule::TRIGGER_LEAD_MESSAGE) {
            return 0;
        }

        $minutes = ((array) $rule->trigger_config)['window_minutes'] ?? 60;

        return is_numeric($minutes) ? min(1440, max(1, (int) $minutes)) : 60;
    }

    /** Lowercase, without accents, single spaces: how words and messages are compared. */
    public static function normalized(string $text): string
    {
        return self::normalize($text);
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', Str::ascii(mb_strtolower($text))));
    }

    /** A required id: both present and equal. */
    private static function same(mixed $expected, mixed $actual): bool
    {
        return filled($expected) && filled($actual) && (int) $expected === (int) $actual;
    }

    /** An optional filter: empty in the rule means "any". */
    private static function optional(mixed $expected, mixed $actual): bool
    {
        return blank($expected) || (filled($actual) && (int) $expected === (int) $actual);
    }

    private static function optionalText(mixed $expected, mixed $actual): bool
    {
        return blank($expected) || (string) $expected === (string) $actual;
    }
}
