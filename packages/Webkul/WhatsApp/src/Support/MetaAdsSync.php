<?php

namespace Webkul\WhatsApp\Support;

use Illuminate\Support\Carbon;
use Webkul\WhatsApp\Api\Support\AdsIngest;
use Webkul\WhatsApp\Channels\Ads\MetaAdsClient;
use Webkul\WhatsApp\Models\AdConnection;

/**
 * Brings the spend and results of an ad account into ad_insights_daily, the same rows an automation
 * would push to POST /api/v1/ads/insights.
 */
final class MetaAdsSync
{
    /** Meta keeps adjusting recent days, so every round reads them again. */
    public const ROUTINE_DAYS = 3;

    public const HISTORY_DAYS = 180;

    /** Meta refuses long periods at ad level (500, subcode 99): the period is read in slices. */
    private const SLICE_DAYS = 7;

    /**
     * @return int rows written
     */
    public function sync(AdConnection $connection, int $days): int
    {
        $client = MetaAdsClient::withToken($connection->access_token);
        $account = $connection->account_id;

        $names = [];

        foreach ($client->customConversions($account) as $conversion) {
            $names[(string) $conversion['id']] = (string) $conversion['name'];
        }

        $funnels = self::funnels($client->adSets($account), $names, $connection->funnel_rule);

        $today = Carbon::now(config('app.timezone'))->startOfDay();
        $from = $today->copy()->subDays($days);
        $written = 0;

        while ($from->lte($today)) {
            $to = $from->copy()->addDays(self::SLICE_DAYS - 1)->min($today);

            $rows = self::rows($account, $client->insights($account, $from->toDateString(), $to->toDateString()), $names, $funnels);

            foreach (array_chunk($rows, 500) as $chunk) {
                $written += AdsIngest::store($chunk);
            }

            $from = $to->copy()->addDay();
        }

        return $written;
    }

    /**
     * The funnel each ad set optimises for. "custom_conversion" only names custom conversions;
     * "objective" also names pixel purchases, pixel leads and native lead forms.
     *
     * @return array<string, string> ad set id => funnel
     */
    public static function funnels(array $adSets, array $conversionNames, string $rule): array
    {
        $funnels = [];

        foreach ($adSets as $adSet) {
            $object = (array) ($adSet['promoted_object'] ?? []);
            $funnel = $conversionNames[(string) ($object['custom_conversion_id'] ?? '')] ?? null;

            if ($funnel === null && $rule === 'objective') {
                $pixel = ! empty($object['pixel_id']);
                $event = $object['custom_event_type'] ?? null;

                $funnel = match (true) {
                    $pixel && $event === 'PURCHASE' => 'Compra no pixel',
                    $pixel && $event === 'LEAD'     => 'Lead no pixel',
                    ! empty($object['page_id'])     => 'Formulário nativo (Lead Ads)',
                    default                         => null,
                };
            }

            if ($funnel !== null) {
                $funnels[(string) $adSet['id']] = $funnel;
            }
        }

        return $funnels;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function rows(string $accountId, array $insights, array $conversionNames, array $funnels): array
    {
        $text = fn ($value, int $length = 255) => $value === null ? null : mb_substr((string) $value, 0, $length);

        return array_map(function (array $insight) use ($accountId, $conversionNames, $funnels, $text) {
            $results = [];

            foreach ((array) ($insight['actions'] ?? []) as $action) {
                $type = (string) ($action['action_type'] ?? '');

                if ($type === 'lead') {
                    $results['lead'] = (float) ($action['value'] ?? 0);
                } elseif (str_starts_with($type, 'offsite_conversion.custom.')) {
                    $id = substr($type, strlen('offsite_conversion.custom.'));
                    $results[$conversionNames[$id] ?? 'Conversão '.$id] = (float) ($action['value'] ?? 0);
                }
            }

            return [
                'account_id'    => $accountId,
                'date'          => $insight['date_start'],
                'ad_id'         => (string) $insight['ad_id'],
                'ad_name'       => $text($insight['ad_name'] ?? null),
                'adset_id'      => $text($insight['adset_id'] ?? null, 40),
                'adset_name'    => $text($insight['adset_name'] ?? null),
                'campaign_id'   => $text($insight['campaign_id'] ?? null, 40),
                'campaign_name' => $text($insight['campaign_name'] ?? null),
                'platform'      => $text($insight['publisher_platform'] ?? '', 30),
                'funnel'        => $text($funnels[(string) ($insight['adset_id'] ?? '')] ?? null, 120),
                'spend'         => $insight['spend'] ?? 0,
                'impressions'   => $insight['impressions'] ?? 0,
                'clicks'        => $insight['clicks'] ?? 0,
                'results'       => $results,
            ];
        }, array_values($insights));
    }
}
