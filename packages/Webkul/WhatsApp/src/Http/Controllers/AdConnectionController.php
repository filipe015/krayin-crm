<?php

namespace Webkul\WhatsApp\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Webkul\WhatsApp\Channels\Ads\MetaAdsClient;
use Webkul\WhatsApp\Channels\Ads\MetaAdsException;
use Webkul\WhatsApp\Channels\Cloud\CloudApiException;
use Webkul\WhatsApp\Channels\Cloud\EmbeddedSignup;
use Webkul\WhatsApp\Models\AdConnection;
use Webkul\WhatsApp\Support\MetaAdsSync;

/**
 * Anúncios → Conta de anúncios: the Meta accounts the CRM reads by itself. The token goes in and
 * never comes back out.
 */
class AdConnectionController extends Controller
{
    /** Between Meta's login window and the choice of accounts, the token waits here, encrypted. */
    private const PENDING = 'ads.meta_login';

    private const PENDING_MINUTES = 10;

    public function index(): View
    {
        return view('whatsapp::ads.connections', [
            'connections' => $this->connections(),
            'urls'        => [
                'list'  => route('admin.ads.connections.list'),
                'store' => route('admin.ads.connections.store'),
                'item'  => route('admin.ads.connections.update', ['connection' => '__ID__']),
                'sync'  => route('admin.ads.connections.sync', ['connection' => '__ID__']),
                'back'     => route('admin.ads.index'),
                'facebook' => route('admin.ads.connections.facebook'),
                'choose'   => route('admin.ads.connections.choose'),
            ],
            'login'       => [
                'ready'    => self::loginConfigured(),
                'appId'    => self::loginApp()['id'],
                'configId' => (string) config('whatsapp.ads.config_id'),
                'version'  => (string) config('whatsapp.cloud.graph_version', 'v23.0'),
            ],
        ]);
    }

    public function list(): JsonResponse
    {
        return response()->json(['connections' => $this->connections()]);
    }

    /**
     * "Conectar com Facebook", first half: the browser brings the one-time code of Meta's login
     * window; the token is obtained here and the accounts shared with it are offered back.
     */
    public function facebook(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'min:10', 'max:4000']]);

        abort_unless(self::loginConfigured(), 422, trans('whatsapp::app.ads_connections.fb_not_configured'));

        $request->session()->forget(self::PENDING);

        try {
            $app = self::loginApp();
            $token = (new EmbeddedSignup(app(Factory::class), $app['id'], $app['secret'], (string) config('whatsapp.cloud.graph_version', 'v23.0')))
                ->exchangeCode($data['code']);
            $accounts = MetaAdsClient::withToken($token)->grantedAccounts();
        } catch (CloudApiException|MetaAdsException $e) {
            return response()->json(['message' => trans('whatsapp::app.ads_connections.fb_failed', ['reason' => $e->getMessage()])], 422);
        }

        if ($accounts === []) {
            return response()->json(['message' => trans('whatsapp::app.ads_connections.fb_no_accounts')], 422);
        }

        $request->session()->put(self::PENDING, [
            'token'    => Crypt::encryptString($token),
            'accounts' => $accounts,
            'expires'  => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp(),
        ]);

        $connected = AdConnection::query()->pluck('account_id')->all();

        return response()->json(['accounts' => array_map(
            fn (array $account) => $account + ['connected' => in_array($account['account_id'], $connected, true)],
            $accounts,
        )]);
    }

    /**
     * "Conectar com Facebook", second half: the accounts the person ticked.
     */
    public function choose(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_ids'   => ['required', 'array', 'min:1', 'max:50'],
            'account_ids.*' => ['required', 'string', 'distinct'],
            'funnel_rule'   => ['required', Rule::in(AdConnection::FUNNEL_RULES)],
        ]);

        $pending = $request->session()->get(self::PENDING);

        abort_unless($pending && $pending['expires'] >= now()->getTimestamp(), 422, trans('whatsapp::app.ads_connections.fb_expired'));

        $granted = array_column($pending['accounts'], null, 'account_id');

        // Only what Meta listed for this login; anything else was not shared with the token.
        abort_if(array_diff($data['account_ids'], array_map('strval', array_keys($granted))) !== [], 422, trans('whatsapp::app.ads_connections.fb_unknown_account'));

        $token = Crypt::decryptString($pending['token']);

        foreach ($data['account_ids'] as $id) {
            $this->connect($id, $granted[$id]['name'], $token, $data['funnel_rule']);
        }

        $request->session()->forget(self::PENDING);

        return response()->json(['connections' => $this->connections()], 201);
    }

    /**
     * Connect an account, or replace the token of one already connected. Saved only if Meta
     * accepts the pair.
     */
    public function store(Request $request): JsonResponse
    {
        $request->merge([
            'account_id'   => preg_replace('/^act_/i', '', trim((string) $request->input('account_id'))),
            'access_token' => trim((string) $request->input('access_token')),
        ]);

        $data = $request->validate([
            'account_id'   => ['required', 'regex:/^\d{5,30}$/'],
            'access_token' => ['required', 'string', 'min:20', 'max:1000', 'regex:/^[A-Za-z0-9_\-|.]+$/'],
            'funnel_rule'  => ['required', Rule::in(AdConnection::FUNNEL_RULES)],
        ]);

        try {
            $account = MetaAdsClient::withToken($data['access_token'])->account($data['account_id']);
        } catch (MetaAdsException $e) {
            return response()->json(['message' => trans('whatsapp::app.ads_connections.refused', ['reason' => $e->getMessage()])], 422);
        }

        $this->connect($data['account_id'], $account['name'], $data['access_token'], $data['funnel_rule']);

        return response()->json(['connections' => $this->connections()], 201);
    }

    public function update(Request $request, AdConnection $connection): JsonResponse
    {
        $data = $request->validate([
            'is_active'   => ['sometimes', 'boolean'],
            'funnel_rule' => ['sometimes', Rule::in(AdConnection::FUNNEL_RULES)],
        ]);

        $connection->fill($data)->save();

        return response()->json(['connections' => $this->connections()]);
    }

    /**
     * Ask for a round now (recent days) or for the history; the scheduler picks it up within a minute.
     */
    public function sync(Request $request, AdConnection $connection): JsonResponse
    {
        $data = $request->validate(['days' => ['required', Rule::in([MetaAdsSync::ROUTINE_DAYS, MetaAdsSync::HISTORY_DAYS])]]);

        abort_unless($connection->is_active, 422, trans('whatsapp::app.ads_connections.paused_refusal'));

        $connection->fill(['requested_days' => max((int) $connection->requested_days, (int) $data['days'])])->save();

        return response()->json(['connections' => $this->connections()]);
    }

    /**
     * Forgets the token. The data already brought stays in the reports.
     */
    public function destroy(AdConnection $connection): JsonResponse
    {
        $connection->delete();

        return response()->json(['connections' => $this->connections()]);
    }

    private static function loginConfigured(): bool
    {
        $app = self::loginApp();

        return $app['id'] !== '' && $app['secret'] !== '' && filled(config('whatsapp.ads.config_id'));
    }

    /**
     * The Meta app behind the ads login: its own pair when either half is set, otherwise the
     * WhatsApp one. Never mixed, so one app's secret is not sent along with another app's id.
     *
     * @return array{id: string, secret: string}
     */
    private static function loginApp(): array
    {
        $own = filled(config('whatsapp.ads.app_id')) || filled(config('whatsapp.ads.app_secret'));
        $from = $own ? 'whatsapp.ads' : 'whatsapp.cloud';

        return ['id' => (string) config($from.'.app_id'), 'secret' => (string) config($from.'.app_secret')];
    }

    private function connect(string $accountId, ?string $name, string $token, string $funnelRule): void
    {
        $connection = AdConnection::query()->firstOrNew(['account_id' => $accountId]);

        $connection->fill([
            'name'           => $name,
            'access_token'   => $token,
            'funnel_rule'    => $funnelRule,
            'is_active'      => true,
            'requested_days' => max((int) $connection->requested_days, MetaAdsSync::ROUTINE_DAYS),
        ])->forceFill(['status' => 'idle', 'last_error' => null])->save();
    }

    private function connections(): array
    {
        $moment = fn ($date) => $date?->timezone(config('app.timezone'))->format('d/m/Y H:i');

        return AdConnection::query()->orderBy('id')->get()->map(fn (AdConnection $connection) => [
            'id'             => $connection->id,
            'account_id'     => $connection->account_id,
            'name'           => $connection->name,
            'funnel_rule'    => $connection->funnel_rule,
            'is_active'      => $connection->is_active,
            'status'         => $connection->status,
            'requested_days' => $connection->requested_days,
            'last_synced_at' => $moment($connection->last_synced_at),
            'last_rows'      => $connection->last_rows,
            'last_error'     => $connection->last_error,
        ])->all();
    }
}
