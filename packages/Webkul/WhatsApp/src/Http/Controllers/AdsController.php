<?php

namespace Webkul\WhatsApp\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Webkul\WhatsApp\Api\Support\AdsOverview;
use Webkul\WhatsApp\Api\Support\AdsPerformance;
use Webkul\WhatsApp\Models\AdConnection;

/**
 * Anúncios: Meta Ads spend against the leads, by campaign, ad set or ad (matched by UTM).
 */
class AdsController extends Controller
{
    public function index(): View
    {
        return view('whatsapp::ads.index', [
            'urls' => [
                'overview' => route('admin.ads.overview'),
                'settings' => route('admin.ads.settings'),
            ],
            'start' => now()->startOfMonth()->format('Y-m-d'),
            'end' => now()->format('Y-m-d'),
            'accounts' => $this->accounts(),
            'canEdit' => bouncer()->hasPermission('ads'),
            'connectionsUrl' => bouncer()->hasPermission('ads.connections') ? route('admin.ads.connections.index') : null,
        ]);
    }

    /**
     * The dashboard for a period (start and end, both included) or for one month; this month by default.
     */
    public function overview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'start' => ['nullable', 'date_format:Y-m-d', 'required_with:end'],
            'end'   => ['nullable', 'date_format:Y-m-d', 'required_with:start', 'after_or_equal:start'],
            'account_id' => ['nullable', 'string', 'max:40'],
        ]);

        $accountId = $data['account_id'] ?? null;
        $zone = config('app.timezone');

        if (isset($data['start'])) {
            $from = Carbon::createFromFormat('Y-m-d', $data['start'], $zone)->startOfDay();
            $to = Carbon::createFromFormat('Y-m-d', $data['end'], $zone)->startOfDay();

            // A year of days is already a long chart; beyond that it is not a dashboard.
            abort_if($from->diffInDays($to) > 366, 422);

            return response()->json(app(AdsOverview::class)->range($from, $to, $accountId));
        }

        $month = Carbon::createFromFormat('Y-m-d', ($data['month'] ?? now()->format('Y-m')).'-01', $zone)->startOfDay();

        return response()->json(app(AdsOverview::class)->month($month, $accountId));
    }

    /**
     * Percentage of tax added on top of the investment.
     */
    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['tax_percent' => ['required', 'numeric', 'min:0', 'max:100']]);

        AdsOverview::saveTaxPercent((float) $data['tax_percent']);

        return response()->json(['tax_percent' => AdsOverview::taxPercent()]);
    }

    public function data(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end'   => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'level' => ['nullable', 'in:campaign,adset,ad'],
            'account_id' => ['nullable', 'string', 'max:40'],
        ]);

        $from = Carbon::parse($data['start'], config('app.timezone'))->startOfDay();
        $to = Carbon::parse($data['end'], config('app.timezone'))->endOfDay();

        abort_if($from->diffInDays($to) > 366, 422);

        return response()->json(app(AdsPerformance::class)->report($from, $to, $data['level'] ?? 'campaign', $data['account_id'] ?? null));
    }

    /**
     * The ad accounts the screen can be narrowed to: the connected ones and any that already have
     * spend (an installation fed only by the API has no connection to read the name from).
     *
     * @return array<int, array{id: string, name: string}>
     */
    private function accounts(): array
    {
        $names = AdConnection::query()->pluck('name', 'account_id');

        return DB::table('ad_insights_daily')->distinct()->pluck('account_id')
            ->merge($names->keys())
            ->unique()
            ->map(fn ($id) => ['id' => (string) $id, 'name' => (string) ($names[$id] ?? '') ?: 'act_'.$id])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
