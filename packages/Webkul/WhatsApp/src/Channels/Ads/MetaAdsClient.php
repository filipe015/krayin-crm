<?php

namespace Webkul\WhatsApp\Channels\Ads;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Sleep;

/**
 * Read-only calls to the Meta Marketing API (permission ads_read). The token travels in the
 * Authorization header and is never logged.
 */
final class MetaAdsClient
{
    private const HOST = 'https://graph.facebook.com/';

    private const ATTEMPTS = 3;

    public function __construct(
        private readonly Factory $http,
        private readonly string $token,
        private readonly string $version = 'v23.0',
    ) {}

    public static function withToken(string $token): self
    {
        return new self(app(Factory::class), $token, (string) config('whatsapp.cloud.graph_version', 'v23.0'));
    }

    /**
     * The ad accounts the person shared in Meta's login window. A system-user token lists them as
     * "assigned", a personal token as "adaccounts": both are asked and merged.
     *
     * @return list<array{account_id: string, name: ?string, currency: ?string}>
     */
    public function grantedAccounts(): array
    {
        $accounts = [];
        $refusal = null;

        foreach (['me/adaccounts', 'me/assigned_ad_accounts'] as $edge) {
            try {
                foreach ($this->pages($edge, ['fields' => 'account_id,name,currency', 'limit' => 200], 10) as $account) {
                    $id = (string) ($account['account_id'] ?? '');

                    if ($id !== '') {
                        $accounts[$id] = ['account_id' => $id, 'name' => $account['name'] ?? null, 'currency' => $account['currency'] ?? null];
                    }
                }
            } catch (MetaAdsException $e) {
                $refusal = $e;
            }
        }

        if ($accounts === [] && $refusal) {
            throw $refusal;
        }

        return array_values($accounts);
    }

    /**
     * @return array{name: ?string, currency: ?string}
     */
    public function account(string $accountId): array
    {
        $body = $this->get($this->url('act_'.$accountId), ['fields' => 'name,currency']);

        return ['name' => $body['name'] ?? null, 'currency' => $body['currency'] ?? null];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function customConversions(string $accountId): array
    {
        return $this->pages('act_'.$accountId.'/customconversions', ['fields' => 'id,name', 'limit' => 200], 10);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function adSets(string $accountId): array
    {
        return $this->pages('act_'.$accountId.'/adsets', [
            'fields'           => 'id,promoted_object',
            'effective_status' => json_encode(['ACTIVE', 'PAUSED', 'ARCHIVED', 'CAMPAIGN_PAUSED', 'ADSET_PAUSED', 'IN_PROCESS', 'WITH_ISSUES']),
            'limit'            => 500,
        ], 40);
    }

    /**
     * One row per ad per day per platform, both dates included.
     *
     * @return list<array<string, mixed>>
     */
    public function insights(string $accountId, string $since, string $until): array
    {
        return $this->pages('act_'.$accountId.'/insights', [
            'level'          => 'ad',
            'time_increment' => 1,
            'breakdowns'     => 'publisher_platform',
            'time_range'     => json_encode(['since' => $since, 'until' => $until]),
            'fields'         => 'date_start,campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,spend,impressions,clicks,actions',
            'limit'          => 500,
        ], 80);
    }

    private function url(string $path): string
    {
        return self::HOST.$this->version.'/'.$path;
    }

    /**
     * Follows Meta's pagination to the end. A list cut short would understate the spend, so going
     * past the limit is an error.
     *
     * @return list<array<string, mixed>>
     */
    private function pages(string $path, array $query, int $maxPages): array
    {
        $url = $this->url($path);
        $items = [];

        for ($page = 0; $page < $maxPages; $page++) {
            $body = $this->get($url, $query);

            array_push($items, ...array_values((array) ($body['data'] ?? [])));

            $next = $body['paging']['next'] ?? null;

            if (! is_string($next) || $next === '') {
                return $items;
            }

            // The token goes wherever we ask next: only Meta's own address.
            if (! str_starts_with($next, self::HOST)) {
                throw new MetaAdsException('Meta answered with an unexpected pagination address.');
            }

            // The next address already carries its query.
            [$url, $query] = [$next, null];
        }

        throw new MetaAdsException('Meta returned more pages than expected; try a shorter period.');
    }

    private function get(string $url, ?array $query): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->http->withToken($this->token)->acceptJson()->timeout(60)->get($url, $query);
            } catch (ConnectionException) {
                // The original message carries the full address; it is not repeated.
                $response = null;
            }

            if ($response?->successful()) {
                return (array) $response->json();
            }

            if (($response === null || $response->serverError()) && $attempt < self::ATTEMPTS) {
                Sleep::for($attempt * 3)->seconds();

                continue;
            }

            if ($response === null) {
                throw new MetaAdsException('Meta did not answer in time.');
            }

            $message = (string) ($response->json('error.message') ?: 'Meta answered '.$response->status().'.');
            $code = $response->json('error.code');

            throw new MetaAdsException(mb_substr(str_replace($this->token, '***', $message), 0, 400).($code ? ' (código '.(int) $code.')' : ''));
        }
    }
}
