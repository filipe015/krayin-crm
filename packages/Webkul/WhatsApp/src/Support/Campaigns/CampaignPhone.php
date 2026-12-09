<?php

namespace Webkul\WhatsApp\Support\Campaigns;

use Webkul\WhatsApp\Support\PhoneNumberMatcher;

/**
 * The single spelling of a phone used by campaigns and opt-outs, so the same person is
 * recognised with or without the ninth digit and the country code.
 */
final class CampaignPhone
{
    /**
     * Digits with the Brazilian country code and, for mobiles, the ninth digit. Null when it
     * does not look like a Brazilian number (DDD + 8 or 9 digits).
     */
    public static function canonical(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);

        if (in_array(strlen($digits), [10, 11], true)) {
            $digits = '55'.$digits;
        }

        if (! in_array(strlen($digits), [12, 13], true) || ! str_starts_with($digits, '55') || (int) substr($digits, 2, 2) < 11) {
            return null;
        }

        $variants = PhoneNumberMatcher::variants($digits);
        usort($variants, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $variants[0] ?? $digits;
    }

    public static function ddd(string $canonical): string
    {
        return substr($canonical, 2, 2);
    }

    /**
     * First contact number of a person (the "contact_numbers" JSON), canonical.
     */
    public static function ofPerson(mixed $contactNumbers): ?string
    {
        if (is_string($contactNumbers)) {
            $contactNumbers = json_decode($contactNumbers, true);
        }

        if (! is_array($contactNumbers) || $contactNumbers === []) {
            return null;
        }

        $first = reset($contactNumbers);

        return self::canonical(is_array($first) ? (string) ($first['value'] ?? '') : (string) $first);
    }
}
