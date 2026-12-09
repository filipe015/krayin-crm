<?php

namespace Webkul\WhatsApp\Support\Campaigns;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Webkul\WhatsApp\Models\OptOut;

/**
 * The permanent "do not send me campaigns" list. Manual service keeps working for these people;
 * campaigns and automatic follow-ups do not.
 */
final class OptOuts
{
    public static function has(?string $phone): bool
    {
        $canonical = CampaignPhone::canonical($phone);

        if ($canonical === null || ! CampaignSchema::ready()) {
            return false;
        }

        return OptOut::query()->where('phone', $canonical)->exists();
    }

    /**
     * @param  list<string>  $canonicals
     * @return array<string, true>
     */
    public static function among(array $canonicals): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($canonicals)), 1000) as $chunk) {
            foreach (OptOut::query()->whereIn('phone', $chunk)->pluck('phone') as $phone) {
                $found[$phone] = true;
            }
        }

        return $found;
    }

    public static function add(string $phone, string $source, ?int $campaignId = null, ?int $userId = null): ?OptOut
    {
        $canonical = CampaignPhone::canonical($phone);

        if ($canonical === null) {
            return null;
        }

        try {
            return OptOut::query()->firstOrCreate(
                ['phone' => $canonical],
                ['source' => $source, 'campaign_id' => $campaignId, 'created_by' => $userId],
            );
        } catch (UniqueConstraintViolationException) {
            return OptOut::query()->where('phone', $canonical)->first();
        }
    }

    /**
     * Compared without case, accents and extra spaces: "Não quero receber" = "nao  QUERO receber ".
     */
    public static function normalize(?string $text): string
    {
        $text = mb_strtolower(trim((string) $text));

        return trim((string) preg_replace('/\s+/u', ' ', Str::ascii($text)));
    }
}
