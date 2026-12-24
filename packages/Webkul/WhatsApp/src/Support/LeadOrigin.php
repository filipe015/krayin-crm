<?php

namespace Webkul\WhatsApp\Support;

use Illuminate\Support\Facades\DB;
use Webkul\Lead\Models\Lead;

/**
 * Where a lead came from, for the Inbox side panel: the UTM parameters saved on the lead (it came
 * through a page) and the names behind a click-to-WhatsApp ad, which only brings the ad id.
 */
final class LeadOrigin
{
    public const PARAMETERS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    /**
     * UTMs of the lead, from its custom fields or, when a field is missing or empty, from the
     * "UTM source: ..." lines some automations write in the description.
     *
     * @return array<string, string> only the filled ones
     */
    public static function utm(Lead $lead): array
    {
        $attributes = self::attributes();

        $values = $attributes === [] ? collect() : DB::table('attribute_values')
            ->where('entity_type', 'leads')
            ->where('entity_id', $lead->id)
            ->whereIn('attribute_id', $attributes)
            ->pluck('text_value', 'attribute_id');

        $found = [];

        foreach (self::PARAMETERS as $parameter) {
            $value = trim((string) ($values[$attributes[$parameter] ?? 0] ?? ''));
            $value = $value !== '' ? $value : self::fromDescription((string) $lead->description, $parameter);

            if ($value !== '' && $value !== '-') {
                $found[$parameter] = $value;
            }
        }

        return $found;
    }

    /**
     * Campaign, ad set and ad names of an ad id, from the synced Meta Ads data.
     *
     * @return array{campaign: ?string, adset: ?string, ad: ?string}|null
     */
    public static function ad(?string $adId): ?array
    {
        if (blank($adId)) {
            return null;
        }

        $row = DB::table('ad_insights_daily')
            ->where('ad_id', $adId)
            ->orderByDesc('date')
            ->first(['campaign_name', 'adset_name', 'ad_name']);

        return $row ? ['campaign' => $row->campaign_name, 'adset' => $row->adset_name, 'ad' => $row->ad_name] : null;
    }

    /**
     * Lead fields that hold each UTM, found by code or name ("utm_source", "UTM Source"...).
     *
     * @return array<string, int> parameter => attribute id
     */
    private static function attributes(): array
    {
        $normalize = fn (?string $text) => preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim((string) $text)));

        $fields = DB::table('attributes')->where('entity_type', 'leads')->orderBy('id')->get(['id', 'code', 'name']);

        $found = [];

        foreach (self::PARAMETERS as $parameter) {
            $field = $fields->first(fn ($field) => $normalize($field->code) === $parameter || $normalize($field->name) === $parameter)
                ?? $fields->first(fn ($field) => str_contains($normalize($field->code), $parameter) || str_contains($normalize($field->name), $parameter));

            if ($field) {
                $found[$parameter] = (int) $field->id;
            }
        }

        return $found;
    }

    private static function fromDescription(string $description, string $parameter): string
    {
        $label = 'utm[ _]'.substr($parameter, 4);

        return preg_match('/'.$label.':[ \t]*([^\r\n]*)/iu', $description, $match) ? trim($match[1]) : '';
    }
}
