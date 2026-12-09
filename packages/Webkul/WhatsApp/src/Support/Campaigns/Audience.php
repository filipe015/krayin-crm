<?php

namespace Webkul\WhatsApp\Support\Campaigns;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Webkul\WhatsApp\Models\Campaign;
use Webkul\WhatsApp\Models\CampaignRecipient;

/**
 * Who a campaign goes to: the leads matching its filters (and the logged user's restrictions), one
 * recipient per phone (first phone of the person, most recent lead), minus the people excluded for
 * a reason the screen shows (no valid phone, opt-out, already in another campaign, other active deal).
 */
final class Audience
{
    public const FILTER_KEYS = ['pipeline_id', 'stage_ids', 'tag_ids', 'lost_reasons', 'source_ids', 'ddd_mode', 'ddds'];

    public function __construct(private Campaign $campaign) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed> only the known keys, typed
     */
    public static function cleanFilters(array $filters): array
    {
        $ints = fn ($list) => array_values(array_unique(array_filter(array_map('intval', (array) $list))));

        $ddds = array_values(array_unique(array_filter(
            array_map(fn ($ddd) => preg_replace('/\D/', '', (string) $ddd), (array) ($filters['ddds'] ?? [])),
            fn ($ddd) => strlen($ddd) === 2,
        )));

        return [
            'pipeline_id' => ! empty($filters['pipeline_id']) ? (int) $filters['pipeline_id'] : null,
            'stage_ids' => $ints($filters['stage_ids'] ?? []),
            'tag_ids' => $ints($filters['tag_ids'] ?? []),
            'lost_reasons' => array_values(array_unique(array_filter(array_map(fn ($reason) => self::reasonKey((string) $reason), (array) ($filters['lost_reasons'] ?? []))))),
            'source_ids' => $ints($filters['source_ids'] ?? []),
            'ddd_mode' => in_array($filters['ddd_mode'] ?? null, ['only', 'except'], true) && $ddds !== [] ? $filters['ddd_mode'] : null,
            'ddds' => $ddds,
        ];
    }

    public static function reasonKey(string $reason): string
    {
        return mb_strtolower(trim($reason));
    }

    /**
     * @return array{candidates: list<array{phone: string, person_id: int, lead_id: int, stage_id: int|null}>, stats: array<string, int>}
     */
    public function compute(): array
    {
        $filters = self::cleanFilters((array) $this->campaign->filters);

        $stats = ['matched' => 0, 'no_phone' => 0, 'opted_out' => 0, 'other_campaign' => 0, 'active_lead' => 0, 'eligible' => 0];

        /** @var array<string, array{phone: string, person_id: int, lead_id: int, persons: array<int, true>}> $byPhone */
        $byPhone = [];
        $personPhone = [];
        $matchedLeads = [];

        // Most recent lead first: the first lead seen of a person is the one the campaign talks about.
        foreach ($this->leads($filters)->orderByDesc('leads.created_at')->orderByDesc('leads.id')->cursor() as $row) {
            $matchedLeads[(int) $row->id] = true;
            $personId = (int) $row->person_id;

            if (array_key_exists($personId, $personPhone)) {
                continue;
            }

            $phone = $personId > 0 ? CampaignPhone::ofPerson($row->contact_numbers) : null;
            $personPhone[$personId] = $phone;

            if ($phone === null) {
                $stats['no_phone']++;

                continue;
            }

            if (! $this->dddAllowed($phone, $filters)) {
                continue;
            }

            if (isset($byPhone[$phone])) {
                $byPhone[$phone]['persons'][$personId] = true;

                continue;
            }

            $byPhone[$phone] = [
                'phone' => $phone,
                'person_id' => $personId,
                'lead_id' => (int) $row->id,
                'stage_id' => $row->lead_pipeline_stage_id !== null ? (int) $row->lead_pipeline_stage_id : null,
                'persons' => [$personId => true],
            ];
        }

        $stats['matched'] = count($byPhone) + $stats['no_phone'];

        $phones = array_keys($byPhone);
        $optedOut = OptOuts::among($phones);
        $busy = $this->inOtherCampaigns($phones);
        $active = $this->campaign->exclude_active ? $this->withOtherActiveLead($byPhone, $matchedLeads) : [];

        $candidates = [];

        foreach ($byPhone as $phone => $candidate) {
            $reason = match (true) {
                isset($optedOut[$phone]) => 'opted_out',
                isset($busy[$phone]) => 'other_campaign',
                isset($active[$phone]) => 'active_lead',
                default => null,
            };

            if ($reason !== null) {
                $stats[$reason]++;

                continue;
            }

            unset($candidate['persons']);
            $candidates[] = $candidate;
        }

        $stats['eligible'] = count($candidates);

        return ['candidates' => $candidates, 'stats' => $stats];
    }

    /**
     * Replaces the pending recipients of a draft by a fresh computation. Removed people stay removed.
     * Runs with the campaign row locked and only while it is still a draft: a start (or another
     * rebuild) at the same moment waits, and a campaign already started is never touched.
     *
     * @return array<string, mixed> the counts shown on the screen
     *
     * @throws CampaignNotDraft
     */
    public function rebuild(): array
    {
        return DB::transaction(function () {
            $locked = Campaign::query()->whereKey($this->campaign->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== 'draft') {
                throw new CampaignNotDraft;
            }

            ['candidates' => $candidates, 'stats' => $stats] = $this->compute();

            $removed = CampaignRecipient::query()->where('campaign_id', $this->campaign->id)->where('status', 'removed')->pluck('phone')->flip();

            CampaignRecipient::query()->where('campaign_id', $this->campaign->id)->where('status', '!=', 'removed')->delete();

            $now = now();
            $rows = [];

            foreach ($candidates as $candidate) {
                if (isset($removed[$candidate['phone']])) {
                    continue;
                }

                $rows[] = $candidate + ['campaign_id' => $this->campaign->id, 'status' => 'pending', 'step' => 0, 'created_at' => $now, 'updated_at' => $now];
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                CampaignRecipient::query()->insert($chunk);
            }

            $stats['removed'] = count($candidates) - count($rows);
            $stats['eligible'] = count($rows);

            $this->campaign->audience = $stats + ['built_at' => now()->toIso8601String()];
            $this->campaign->save();

            return $this->campaign->audience;
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function leads(array $filters): Builder
    {
        $query = DB::table('leads')
            ->leftJoin('persons', 'persons.id', '=', 'leads.person_id')
            ->select('leads.id', 'leads.person_id', 'leads.lead_pipeline_stage_id', 'leads.created_at', 'persons.contact_numbers');

        if ($filters['pipeline_id'] !== null) {
            $query->where('leads.lead_pipeline_id', $filters['pipeline_id']);
        }

        if ($filters['stage_ids'] !== []) {
            $query->whereIn('leads.lead_pipeline_stage_id', $filters['stage_ids']);
        }

        if ($filters['tag_ids'] !== []) {
            $query->whereExists(fn ($inner) => $inner->select(DB::raw(1))->from('lead_tags')->whereColumn('lead_tags.lead_id', 'leads.id')->whereIn('lead_tags.tag_id', $filters['tag_ids']));
        }

        if ($filters['lost_reasons'] !== []) {
            $query->whereIn(DB::raw('LOWER(TRIM(leads.lost_reason))'), $filters['lost_reasons']);
        }

        if ($filters['source_ids'] !== []) {
            $query->whereIn('leads.lead_source_id', $filters['source_ids']);
        }

        // The same restrictions as the rest of the CRM: pipelines and whose deals the user sees.
        if (($pipelineIds = bouncer()->getAllowedPipelineIds()) !== null) {
            $query->whereIn('leads.lead_pipeline_id', $pipelineIds ?: [0]);
        }

        if (($userIds = bouncer()->getAuthorizedUserIds()) !== null) {
            $query->whereIn('leads.user_id', $userIds ?: [0]);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function dddAllowed(string $phone, array $filters): bool
    {
        if ($filters['ddd_mode'] === null) {
            return true;
        }

        $listed = in_array(CampaignPhone::ddd($phone), $filters['ddds'], true);

        return $filters['ddd_mode'] === 'only' ? $listed : ! $listed;
    }

    /**
     * Phones still in the sequence of another running or paused campaign.
     *
     * @param  list<string>  $phones
     * @return array<string, true>
     */
    private function inOtherCampaigns(array $phones): array
    {
        $found = [];

        foreach (array_chunk($phones, 1000) as $chunk) {
            $rows = CampaignRecipient::query()
                ->whereIn('phone', $chunk)
                ->whereIn('status', CampaignRecipient::IN_SEQUENCE)
                ->where('campaign_id', '!=', $this->campaign->id)
                ->whereIn('campaign_id', Campaign::query()->whereIn('status', ['running', 'paused'])->select('id'))
                ->pluck('phone');

            foreach ($rows as $phone) {
                $found[$phone] = true;
            }
        }

        return $found;
    }

    /**
     * Phones whose person has another deal (not one of those matched by the filters) that is not
     * lost: open or won. Looked up in the whole CRM, whatever the user may see.
     *
     * @param  array<string, array{persons: array<int, true>}>  $byPhone
     * @param  array<int, true>  $matchedLeads
     * @return array<string, true>
     */
    private function withOtherActiveLead(array $byPhone, array $matchedLeads): array
    {
        $phoneOfPerson = [];

        foreach ($byPhone as $phone => $candidate) {
            foreach (array_keys($candidate['persons']) as $personId) {
                $phoneOfPerson[$personId] = $phone;
            }
        }

        $found = [];

        foreach (array_chunk(array_keys($phoneOfPerson), 1000) as $chunk) {
            $rows = self::activeLeads()->whereIn('leads.person_id', $chunk)->get(['leads.id', 'leads.person_id']);

            foreach ($rows as $row) {
                if (! isset($matchedLeads[(int) $row->id])) {
                    $found[$phoneOfPerson[(int) $row->person_id]] = true;
                }
            }
        }

        return $found;
    }

    /**
     * Deals that are not lost: open or won (a deal without a stage counts as open).
     */
    public static function activeLeads(): Builder
    {
        return DB::table('leads')
            ->leftJoin('lead_pipeline_stages', 'lead_pipeline_stages.id', '=', 'leads.lead_pipeline_stage_id')
            ->where(fn ($query) => $query->whereNull('lead_pipeline_stages.code')->orWhere('lead_pipeline_stages.code', '!=', 'lost'));
    }
}
