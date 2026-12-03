<?php

namespace Webkul\WhatsApp\Api\Support;

use Illuminate\Support\Facades\DB;

/**
 * Writes Meta Ads daily insights, whether they arrive through the API or are fetched by the CRM:
 * one row per ad per day per platform, so sending the same period again only updates it.
 */
final class AdsIngest
{
    /**
     * @param  list<array<string, mixed>>  $rows  account_id, date and ad_id are required
     */
    public static function store(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $now = now();

        $rows = array_map(fn ($row) => [
            'account_id'    => preg_replace('/^act_/', '', $row['account_id']),
            'date'          => $row['date'],
            'ad_id'         => $row['ad_id'],
            'platform'      => mb_strtolower(trim((string) ($row['platform'] ?? ''))),
            'funnel'        => isset($row['funnel']) && trim((string) $row['funnel']) !== '' ? trim($row['funnel']) : null,
            'ad_name'       => $row['ad_name'] ?? null,
            'adset_id'      => $row['adset_id'] ?? null,
            'adset_name'    => $row['adset_name'] ?? null,
            'campaign_id'   => $row['campaign_id'] ?? null,
            'campaign_name' => $row['campaign_name'] ?? null,
            'spend'         => round((float) ($row['spend'] ?? 0), 2),
            'impressions'   => (int) ($row['impressions'] ?? 0),
            'clicks'        => (int) ($row['clicks'] ?? 0),
            'results'       => json_encode((object) array_map('floatval', (array) ($row['results'] ?? []))),
            'created_at'    => $now,
            'updated_at'    => $now,
        ], array_values($rows));

        // Rows sent before the platform breakdown existed (platform '') are replaced by the broken-down
        // ones for the same ad and day, so spend is not counted twice.
        foreach ($rows as $row) {
            if ($row['platform'] !== '') {
                DB::table('ad_insights_daily')
                    ->where('account_id', $row['account_id'])
                    ->where('date', $row['date'])
                    ->where('ad_id', $row['ad_id'])
                    ->where('platform', '')
                    ->delete();
            }
        }

        DB::table('ad_insights_daily')->upsert(
            $rows,
            ['account_id', 'date', 'ad_id', 'platform'],
            ['funnel', 'ad_name', 'adset_id', 'adset_name', 'campaign_id', 'campaign_name', 'spend', 'impressions', 'clicks', 'results', 'updated_at'],
        );

        return count($rows);
    }
}
