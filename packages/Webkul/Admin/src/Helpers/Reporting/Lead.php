<?php

namespace Webkul\Admin\Helpers\Reporting;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Webkul\Lead\Models\Pipeline;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\StageRepository;

class Lead extends AbstractReporting
{
    /**
     * The channel ids.
     */
    protected array $stageIds;

    /**
     * The all stage ids.
     */
    protected array $allStageIds;

    /**
     * The won stage ids.
     */
    protected array $wonStageIds;

    /**
     * The lost stage ids.
     */
    protected array $lostStageIds;

    /**
     * Create a helper instance.
     *
     * @return void
     */
    public function __construct(
        protected LeadRepository $leadRepository,
        protected StageRepository $stageRepository
    ) {
        // Only the pipelines that count in the sales reports (Configurações → Funis: "Conta nos relatórios de vendas").
        $counted = Pipeline::countedIds();

        $this->allStageIds = $this->stageRepository->resetModel()->whereIn('lead_pipeline_id', $counted)->pluck('id')->toArray();

        $this->wonStageIds = $this->stageRepository->resetModel()->whereIn('lead_pipeline_id', $counted)->where('code', 'won')->pluck('id')->toArray();

        $this->lostStageIds = $this->stageRepository->resetModel()->whereIn('lead_pipeline_id', $counted)->where('code', 'lost')->pluck('id')->toArray();

        parent::__construct();
    }

    /**
     * Returns current customers over time
     *
     * @param  string  $period
     */
    public function getTotalLeadsOverTime($period = 'auto'): array
    {
        $this->stageIds = $this->allStageIds;

        $period = $this->determinePeriod($period);

        return $this->getOverTimeStats($this->startDate, $this->endDate, 'leads.id', 'created_at', $period);
    }

    /**
     * Returns current customers over time
     *
     * @param  string  $period
     */
    public function getTotalWonLeadsOverTime($period = 'auto'): array
    {
        $this->stageIds = $this->wonStageIds;

        $period = $this->determinePeriod($period);

        return $this->getOverTimeStats($this->startDate, $this->endDate, 'leads.id', 'closed_at', $period);
    }

    /**
     * Returns current customers over time
     *
     * @param  string  $period
     */
    public function getTotalLostLeadsOverTime($period = 'auto'): array
    {
        $this->stageIds = $this->lostStageIds;

        $period = $this->determinePeriod($period);

        return $this->getOverTimeStats($this->startDate, $this->endDate, 'leads.id', 'closed_at', $period);
    }

    /**
     * Determine the appropriate period based on date range
     *
     * @param  string  $period
     */
    protected function determinePeriod($period = 'auto'): string
    {
        if ($period !== 'auto') {
            return $period;
        }

        $diffInDays = $this->startDate->diffInDays($this->endDate);
        $diffInMonths = $this->startDate->diffInMonths($this->endDate);
        $diffInYears = $this->startDate->diffInYears($this->endDate);

        if ($diffInYears > 3) {
            return 'year';
        } elseif ($diffInMonths > 6) {
            return 'month';
        } elseif ($diffInDays > 60) {
            return 'week';
        } else {
            return 'day';
        }
    }

    /**
     * Retrieves total leads and their progress.
     */
    public function getTotalLeadsProgress(): array
    {
        return [
            'previous' => $previous = $this->getTotalLeads($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getTotalLeads($this->startDate, $this->endDate),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves total leads by date
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getTotalLeads($startDate, $endDate): int
    {
        return $this->leadsQuery('total', $startDate, $endDate)->count();
    }

    /**
     * The deals behind a dashboard card, so the list opened from the card is exactly what was counted:
     * "total" = created in the period (counted pipelines); "won" = won, by closing date.
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function leadsQuery(string $metric, $startDate, $endDate)
    {
        $query = $this->leadRepository->resetModel();

        if ($metric === 'won') {
            return $this->scopeToAuthorizedOwners($query
                ->whereIn('lead_pipeline_stage_id', $this->wonStageIds)
                ->whereBetween('closed_at', [$startDate, $endDate]));
        }

        return $this->scopeToAuthorizedOwners($query
            ->whereIn('lead_pipeline_stage_id', $this->allStageIds)
            ->whereBetween('created_at', [$startDate, $endDate]));
    }

    /**
     * Restricts a leads query to the owners the logged user may see (view permission
     * "individual"/"group"). null = no restriction; an empty list matches nothing.
     *
     * @param  Builder|JoinClause  $query
     * @return mixed
     */
    protected function scopeToAuthorizedOwners($query)
    {
        $userIds = bouncer()->getAuthorizedUserIds();

        if ($userIds !== null) {
            $query->whereIn('leads.user_id', $userIds);
        }

        return $query;
    }

    /**
     * Retrieves average leads per day and their progress.
     */
    public function getAverageLeadsPerDayProgress(): array
    {
        return [
            'previous' => $previous = $this->getAverageLeadsPerDay($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getAverageLeadsPerDay($this->startDate, $this->endDate),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves average leads per day
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getAverageLeadsPerDay($startDate, $endDate): float
    {
        $days = $startDate->diffInDays($endDate);

        if ($days == 0) {
            return 0;
        }

        return $this->getTotalLeads($startDate, $endDate) / $days;
    }

    /**
     * Retrieves total lead value and their progress.
     */
    public function getTotalLeadValueProgress(): array
    {
        return [
            'previous' => $previous = $this->getTotalLeadValue($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getTotalLeadValue($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves total lead value
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getTotalLeadValue($startDate, $endDate): float
    {
        return $this->scopeToAuthorizedOwners($this->leadRepository
            ->resetModel()
            ->whereIn('lead_pipeline_stage_id', $this->allStageIds)
            ->whereBetween('created_at', [$startDate, $endDate]))
            ->sum('lead_value');
    }

    /**
     * Retrieves the average ticket (won revenue / won deals) and its progress.
     */
    public function getAverageLeadValueProgress(): array
    {
        return [
            'previous' => $previous = $this->getAverageLeadValue($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getAverageLeadValue($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Average ticket: the value of the deals won in the period (by closing date) divided by how many were won.
     * Open and lost deals do not count, they have not sold anything.
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getAverageLeadValue($startDate, $endDate): float
    {
        $won = $this->getWonLeads($startDate, $endDate);

        return $won > 0 ? $this->getTotalWonLeadValue($startDate, $endDate) / $won : 0;
    }

    /**
     * Retrieves the number of won deals and its progress.
     */
    public function getWonLeadsProgress(): array
    {
        return [
            'previous' => $previous = $this->getWonLeads($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getWonLeads($this->startDate, $this->endDate),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Deals won in the period, by closing date.
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getWonLeads($startDate, $endDate): int
    {
        return $this->leadsQuery('won', $startDate, $endDate)->count();
    }

    /**
     * Retrieves total won lead value and their progress.
     */
    public function getTotalWonLeadValueProgress(): array
    {
        return [
            'previous' => $previous = $this->getTotalWonLeadValue($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getTotalWonLeadValue($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves average won lead value
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     * @return array
     */
    public function getTotalWonLeadValue($startDate, $endDate): ?float
    {
        return $this->scopeToAuthorizedOwners($this->leadRepository
            ->resetModel()
            ->whereIn('lead_pipeline_stage_id', $this->wonStageIds)
            ->whereBetween('closed_at', [$startDate, $endDate]))
            ->sum('lead_value');
    }

    /**
     * Retrieves the money invested in ads (Meta, from the Anúncios sync), with the tax set in
     * Anúncios, and its progress.
     */
    public function getAdSpendProgress(): array
    {
        return [
            'previous' => $previous = $this->getAdSpend($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getAdSpend($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'tax_percent' => $this->getAdTaxPercent(),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Ad spend of the days in the period plus the tax (Anúncios → imposto %), the same cost the
     * Anúncios screen calls "custo total". 0 where the instance has no ads data.
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     */
    public function getAdSpend($startDate, $endDate): float
    {
        if (! Schema::hasTable('ad_insights_daily')) {
            return 0;
        }

        $spend = (float) DB::table('ad_insights_daily')
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->sum('spend');

        return round($spend * (1 + $this->getAdTaxPercent() / 100), 2);
    }

    /**
     * The tax the installation set on the Anúncios screen (0 when none).
     */
    public function getAdTaxPercent(): float
    {
        return Schema::hasTable('ad_settings') ? (float) (DB::table('ad_settings')->value('tax_percent') ?? 0) : 0;
    }

    /**
     * Retrieves average lost lead value and their progress.
     */
    public function getTotalLostLeadValueProgress(): array
    {
        return [
            'previous' => $previous = $this->getTotalLostLeadValue($this->lastStartDate, $this->lastEndDate),
            'current' => $current = $this->getTotalLostLeadValue($this->startDate, $this->endDate),
            'formatted_total' => core()->formatBasePrice($current),
            'progress' => $this->getPercentageChange($previous, $current),
        ];
    }

    /**
     * Retrieves average lost lead value
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     * @return array
     */
    public function getTotalLostLeadValue($startDate, $endDate): ?float
    {
        return $this->scopeToAuthorizedOwners($this->leadRepository
            ->resetModel()
            ->whereIn('lead_pipeline_stage_id', $this->lostStageIds)
            ->whereBetween('closed_at', [$startDate, $endDate]))
            ->sum('lead_value');
    }

    /**
     * Retrieves total lead value by sources.
     */
    public function getTotalWonLeadValueBySources()
    {
        return $this->scopeToAuthorizedOwners($this->leadRepository
            ->resetModel()
            ->select(
                'lead_sources.name',
                DB::raw('SUM(lead_value) as total')
            )
            ->leftJoin('lead_sources', 'leads.lead_source_id', '=', 'lead_sources.id')
            ->whereIn('lead_pipeline_stage_id', $this->wonStageIds)
            ->whereBetween('leads.closed_at', [$this->startDate, $this->endDate]))
            ->groupBy('lead_source_id')
            ->get();
    }

    /**
     * Retrieves total lead value by types.
     */
    public function getTotalWonLeadValueByTypes()
    {
        return $this->scopeToAuthorizedOwners($this->leadRepository
            ->resetModel()
            ->select(
                'lead_types.name',
                DB::raw('SUM(lead_value) as total')
            )
            ->leftJoin('lead_types', 'leads.lead_type_id', '=', 'lead_types.id')
            ->whereIn('lead_pipeline_stage_id', $this->wonStageIds)
            ->whereBetween('leads.closed_at', [$this->startDate, $this->endDate]))
            ->groupBy('lead_type_id')
            ->get();
    }

    /**
     * Retrieves open leads by states.
     */
    public function getOpenLeadsByStates()
    {
        return $this->stageRepository
            ->resetModel()
            ->select(
                'lead_pipeline_stages.name',
                'lead_pipeline_stages.sort_order',
                DB::raw('COUNT(leads.id) as total')
            )
            ->leftJoin('leads', function ($join) {
                $join->on('leads.lead_pipeline_stage_id', '=', 'lead_pipeline_stages.id')
                    ->whereBetween('leads.created_at', [$this->startDate, $this->endDate]);

                // Owner scope inside the join, so stages without visible leads still show up with 0.
                $this->scopeToAuthorizedOwners($join);
            })
            ->whereNotIn('lead_pipeline_stages.id', $this->lostStageIds)
            ->whereIn('lead_pipeline_stages.id', $this->allStageIds)
            ->groupBy(
                'lead_pipeline_stages.id',
                'lead_pipeline_stages.name',
                'lead_pipeline_stages.sort_order'
            )
            ->orderBy('lead_pipeline_stages.sort_order')
            ->get();
    }

    /**
     * Returns over time stats.
     *
     * @param  Carbon  $startDate
     * @param  Carbon  $endDate
     * @param  string  $valueColumn
     * @param  string  $dateColumn
     * @param  string  $period
     */
    public function getOverTimeStats($startDate, $endDate, $valueColumn, $dateColumn = 'created_at', $period = 'auto'): array
    {
        $period = $this->determinePeriod($period);

        $intervals = $this->generateTimeIntervals($startDate, $endDate, $period);

        $groupColumn = $this->getGroupColumn($dateColumn, $period);

        $query = $this->leadRepository
            ->resetModel()
            ->select(
                DB::raw("$groupColumn AS date"),
                DB::raw('COUNT(DISTINCT id) AS count'),
                DB::raw('SUM('.\DB::getTablePrefix()."$valueColumn) AS total")
            )
            ->whereIn('lead_pipeline_stage_id', $this->stageIds)
            ->whereBetween($dateColumn, [$startDate, $endDate]);

        $query = $this->scopeToAuthorizedOwners($query)
            ->groupBy(DB::raw($groupColumn))
            ->orderBy(DB::raw($groupColumn));

        $results = $query->get();
        $resultLookup = $results->keyBy('date');

        $stats = [];

        foreach ($intervals as $interval) {
            $result = $resultLookup->get($interval['key']);

            $stats[] = [
                'label' => $interval['label'],
                'count' => $result ? (int) $result->count : 0,
                'total' => $result ? (float) $result->total : 0,
            ];
        }

        return $stats;
    }

    /**
     * Generate time intervals based on period
     */
    protected function generateTimeIntervals(Carbon $startDate, Carbon $endDate, string $period): array
    {
        $intervals = [];
        $current = $startDate->copy();

        while ($current <= $endDate) {
            $interval = [
                'key' => $this->formatDateForGrouping($current, $period),
                'label' => $this->formatDateForLabel($current, $period),
            ];

            $intervals[] = $interval;

            switch ($period) {
                case 'day':
                    $current->addDay();

                    break;
                case 'week':
                    $current->addWeek();

                    break;
                case 'month':
                    $current->addMonth();

                    break;
                case 'year':
                    $current->addYear();

                    break;
            }
        }

        return $intervals;
    }

    /**
     * Get the SQL group column based on period
     */
    protected function getGroupColumn(string $dateColumn, string $period): string
    {
        switch ($period) {
            case 'day':
                return "DATE($dateColumn)";
            case 'week':
                return "DATE_FORMAT($dateColumn, '%Y-%u')";
            case 'month':
                return "DATE_FORMAT($dateColumn, '%Y-%m')";
            case 'year':
                return "YEAR($dateColumn)";
            default:
                return "DATE($dateColumn)";
        }
    }

    /**
     * Format date for grouping key
     */
    protected function formatDateForGrouping(Carbon $date, string $period): string
    {
        switch ($period) {
            case 'day':
                return $date->format('Y-m-d');
            case 'week':
                return $date->format('Y-W');
            case 'month':
                return $date->format('Y-m');
            case 'year':
                return $date->format('Y');
            default:
                return $date->format('Y-m-d');
        }
    }

    /**
     * Format date for display label
     */
    protected function formatDateForLabel(Carbon $date, string $period): string
    {
        switch ($period) {
            case 'day':
                return $date->translatedFormat('d M');
            case 'week':
                return (str_starts_with(app()->getLocale(), 'pt') ? 'Semana ' : 'Week ').$date->format('W, Y');
            case 'month':
                return $date->translatedFormat('M Y');
            case 'year':
                return $date->format('Y');
            default:
                return $date->translatedFormat('d M');
        }
    }
}
