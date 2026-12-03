<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Webkul\User\Models\User;
use Webkul\WhatsApp\Channels\Ads\MetaAdsClient;
use Webkul\WhatsApp\Channels\Ads\MetaAdsException;
use Webkul\WhatsApp\Models\AdConnection;
use Webkul\WhatsApp\Support\MetaAdsSync;

uses(DatabaseTransactions::class);

/**
 * The CRM reading a Meta ad account by itself: connection screen, scheduled round and the rows it
 * writes. Meta is always faked. Needs a migrated and seeded database.
 */
const ADS_ACCOUNT = '700000000000123';
const ADS_TOKEN = 'EAAtestTOKENvalue1234567890abcdef';
const ADS_OTHER = '700000000000456';

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();

    test()->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    // Whatever the local database holds stays out of the rounds run here (rolled back afterwards).
    AdConnection::query()->update(['is_active' => false]);

    test()->travelTo(now()->setDate(2031, 8, 20)->setTime(12, 0));
});

function adsConnection(array $attributes = [], array $state = []): AdConnection
{
    $connection = new AdConnection(array_merge([
        'account_id'   => ADS_ACCOUNT,
        'name'         => 'Conta de teste',
        'access_token' => ADS_TOKEN,
        'funnel_rule'  => 'objective',
        'is_active'    => true,
    ], $attributes));

    $connection->forceFill($state)->save();

    return $connection;
}

/**
 * A small ad account: one custom conversion, two ad sets and one insight row per slice asked for.
 */
function fakeMetaAccount(): void
{
    Http::fake(function (Request $request) {
        $url = $request->url();

        if (str_contains($url, '/customconversions')) {
            return Http::response(['data' => [['id' => '55', 'name' => 'Lead - Online']]]);
        }

        if (str_contains($url, '/adsets')) {
            return Http::response(['data' => [
                ['id' => 's1', 'promoted_object' => ['custom_conversion_id' => '55', 'pixel_id' => '9']],
                ['id' => 's2', 'promoted_object' => ['page_id' => '77']],
            ]]);
        }

        if (str_contains($url, '/insights')) {
            $range = json_decode($request->data()['time_range'], true);

            return Http::response(['data' => [[
                'date_start'         => $range['since'],
                'ad_id'              => 'ad-1',
                'ad_name'            => 'Anúncio 1',
                'adset_id'           => 's1',
                'adset_name'         => 'Conjunto 1',
                'campaign_id'        => 'c1',
                'campaign_name'      => 'Campanha 1',
                'publisher_platform' => 'instagram',
                'spend'              => '12.34',
                'impressions'        => '1000',
                'clicks'             => '20',
                'actions'            => [
                    ['action_type' => 'lead', 'value' => '4'],
                    ['action_type' => 'offsite_conversion.custom.55', 'value' => '3'],
                    ['action_type' => 'link_click', 'value' => '20'],
                ],
            ]]]);
        }

        return Http::response(['name' => 'Conta de teste', 'currency' => 'BRL']);
    });
}

function configureAdsLogin(): void
{
    config([
        'whatsapp.cloud.app_id'     => '1111111111',
        'whatsapp.cloud.app_secret' => 'app-secret-for-tests',
        'whatsapp.ads.app_id'       => null,
        'whatsapp.ads.app_secret'   => null,
        'whatsapp.ads.config_id'    => '2222222222',
    ]);
}

/**
 * Meta after the login window: the code becomes a token, which lists the shared accounts on one
 * of the two edges and is refused on the other.
 */
function fakeMetaLogin(array $accounts, string $edge = 'me/adaccounts'): void
{
    Http::fake(function (Request $request) use ($accounts, $edge) {
        $url = $request->url();

        if (str_contains($url, '/oauth/access_token')) {
            return Http::response(['access_token' => ADS_TOKEN]);
        }

        return str_contains($url, '/'.$edge)
            ? Http::response(['data' => $accounts])
            : Http::response(['error' => ['message' => 'Unknown path components', 'code' => 2500]], 400);
    });
}

function adsUser(array $permissions): User
{
    $roleId = DB::table('roles')->insertGetId([
        'name' => 'ZZ anuncios '.uniqid(), 'description' => 'teste', 'permission_type' => 'custom',
        'permissions' => json_encode($permissions),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $id = DB::table('users')->insertGetId([
        'name' => 'ZZ Anuncios', 'email' => 'zz-'.uniqid().'@example.test', 'password' => Hash::make('secret-123'),
        'status' => 1, 'role_id' => $roleId, 'view_permission' => 'global', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return User::findOrFail($id);
}

function storedAdRows()
{
    return DB::table('ad_insights_daily')->where('account_id', ADS_ACCOUNT)->orderBy('date')->get();
}

it('names the funnel of each ad set according to the rule of the account', function () {
    $adSets = [
        ['id' => '1', 'promoted_object' => ['custom_conversion_id' => '55', 'pixel_id' => '9', 'custom_event_type' => 'LEAD']],
        ['id' => '2', 'promoted_object' => ['pixel_id' => '9', 'custom_event_type' => 'PURCHASE']],
        ['id' => '3', 'promoted_object' => ['pixel_id' => '9', 'custom_event_type' => 'LEAD']],
        ['id' => '4', 'promoted_object' => ['page_id' => '77']],
        ['id' => '5'],
    ];

    expect(MetaAdsSync::funnels($adSets, ['55' => 'Lead - Online'], 'objective'))->toBe([
        '1' => 'Lead - Online',
        '2' => 'Compra no pixel',
        '3' => 'Lead no pixel',
        '4' => 'Formulário nativo (Lead Ads)',
    ]);

    expect(MetaAdsSync::funnels($adSets, ['55' => 'Lead - Online'], 'custom_conversion'))->toBe(['1' => 'Lead - Online']);
});

it('turns insights into rows with the results the dashboard reads', function () {
    $rows = MetaAdsSync::rows(ADS_ACCOUNT, [[
        'date_start' => '2031-08-01',
        'ad_id'      => 'ad-9',
        'ad_name'    => str_repeat('x', 400),
        'adset_id'   => 's9',
        'actions'    => [
            ['action_type' => 'lead', 'value' => '2'],
            ['action_type' => 'offsite_conversion.custom.404', 'value' => '1'],
            ['action_type' => 'post_engagement', 'value' => '30'],
        ],
    ]], [], ['s9' => 'Lead no pixel']);

    expect($rows[0]['results'])->toBe(['lead' => 2.0, 'Conversão 404' => 1.0])
        ->and($rows[0]['funnel'])->toBe('Lead no pixel')
        ->and($rows[0]['platform'])->toBe('')
        ->and(mb_strlen($rows[0]['ad_name']))->toBe(255);
});

it('follows the pages of Meta with the token only in the header', function () {
    Http::fake(function (Request $request) {
        return str_contains($request->url(), 'after=abc')
            ? Http::response(['data' => [['id' => '2']]])
            : Http::response(['data' => [['id' => '1']], 'paging' => ['next' => 'https://graph.facebook.com/v23.0/act_1/adsets?after=abc']]);
    });

    $items = MetaAdsClient::withToken(ADS_TOKEN)->adSets('1');

    expect(array_column($items, 'id'))->toBe(['1', '2']);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.ADS_TOKEN));
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), ADS_TOKEN));
});

it('never sends the token to an address that is not Meta', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => [], 'paging' => ['next' => 'https://graph.facebook.com.evil.test/next']])]);

    expect(fn () => MetaAdsClient::withToken(ADS_TOKEN)->adSets('1'))->toThrow(MetaAdsException::class);

    Http::assertSentCount(1);
});

it('tries again when Meta stumbles and hides the token in its errors', function () {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['error' => ['message' => 'Try later']], 500)
        ->push(['name' => 'Conta', 'currency' => 'BRL'])
        ->push(['error' => ['message' => 'Invalid token '.ADS_TOKEN, 'code' => 190]], 400),
    ]);

    expect(MetaAdsClient::withToken(ADS_TOKEN)->account('1')['name'])->toBe('Conta');

    try {
        MetaAdsClient::withToken(ADS_TOKEN)->account('1');
        $this->fail('Expected Meta to refuse.');
    } catch (MetaAdsException $e) {
        expect($e->getMessage())->toBe('Invalid token *** (código 190)');
    }

    // Refusals are not repeated.
    Http::assertSentCount(3);
});

it('brings the period asked for in weekly slices and stores each day once', function () {
    fakeMetaAccount();
    $connection = adsConnection(['requested_days' => 15]);

    $this->artisan('ads:sync-meta')->assertSuccessful();

    $slices = Http::recorded(fn (Request $request) => str_contains($request->url(), '/insights'))
        ->map(fn (array $pair) => json_decode($pair[0]->data()['time_range'], true))
        ->values()->all();

    expect($slices)->toBe([
        ['since' => '2031-08-05', 'until' => '2031-08-11'],
        ['since' => '2031-08-12', 'until' => '2031-08-18'],
        ['since' => '2031-08-19', 'until' => '2031-08-20'],
    ]);

    $rows = storedAdRows();

    expect($rows)->toHaveCount(3)
        ->and($rows[0]->platform)->toBe('instagram')
        ->and($rows[0]->funnel)->toBe('Lead - Online')
        ->and((float) $rows[0]->spend)->toBe(12.34)
        ->and(json_decode($rows[0]->results, true))->toEqual(['lead' => 4, 'Lead - Online' => 3]);

    $connection->refresh();

    expect($connection->status)->toBe('ok')
        ->and($connection->requested_days)->toBeNull()
        ->and($connection->last_rows)->toBe(3)
        ->and($connection->last_error)->toBeNull()
        ->and($connection->last_synced_at)->not->toBeNull();

    $this->artisan('ads:sync-meta', ['--days' => 15])->assertSuccessful();

    expect(storedAdRows())->toHaveCount(3);
});

it('waits two hours between routine rounds and leaves paused accounts alone', function () {
    fakeMetaAccount();
    $connection = adsConnection([], ['last_attempt_at' => now()->subMinutes(30)]);
    $paused = adsConnection(['account_id' => '700000000000999', 'is_active' => false, 'requested_days' => 3]);

    $this->artisan('ads:sync-meta')->assertSuccessful();
    Http::assertNothingSent();

    $this->travel(91)->minutes();

    $this->artisan('ads:sync-meta')->assertSuccessful();

    expect($connection->refresh()->status)->toBe('ok')
        ->and($paused->refresh()->status)->toBe('idle');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'act_700000000000999'));
});

it('records why a round failed without repeating the token', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Session expired for '.ADS_TOKEN, 'code' => 190]], 400)]);
    $connection = adsConnection(['requested_days' => 3]);

    $this->artisan('ads:sync-meta')->assertFailed();

    $connection->refresh();

    expect($connection->status)->toBe('error')
        ->and($connection->last_error)->toBe('Session expired for *** (código 190)')
        ->and($connection->last_synced_at)->toBeNull()
        ->and($connection->requested_days)->toBeNull();
});

it('connects an account Meta accepts and never gives the token back', function () {
    fakeMetaAccount();

    $response = $this->actingAs(getDefaultAdmin(), 'user')->postJson(route('admin.ads.connections.store'), [
        'account_id' => 'act_'.ADS_ACCOUNT, 'access_token' => '  '.ADS_TOKEN.' ', 'funnel_rule' => 'objective',
    ])->assertStatus(201);

    expect($response->getContent())->not->toContain(ADS_TOKEN)
        ->and($response->json('connections.*.account_id'))->toContain(ADS_ACCOUNT);

    $connection = AdConnection::query()->where('account_id', ADS_ACCOUNT)->firstOrFail();

    expect($connection->name)->toBe('Conta de teste')
        ->and($connection->access_token)->toBe(ADS_TOKEN)
        ->and($connection->requested_days)->toBe(3)
        ->and(DB::table('ad_connections')->where('id', $connection->id)->value('access_token'))->not->toContain(ADS_TOKEN)
        ->and($connection->toArray())->not->toHaveKey('access_token');

    $this->get(route('admin.ads.connections.index'))->assertOk()->assertSee('v-ad-connections', false)->assertDontSee(ADS_TOKEN);
    $this->getJson(route('admin.ads.connections.list'))->assertOk()->assertDontSee(ADS_TOKEN);
});

it('saves nothing when Meta refuses the account or the form is wrong', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request.', 'code' => 100]], 400)]);
    $this->actingAs(getDefaultAdmin(), 'user');

    $form = ['account_id' => ADS_ACCOUNT, 'access_token' => ADS_TOKEN, 'funnel_rule' => 'objective'];

    $this->postJson(route('admin.ads.connections.store'), $form)
        ->assertStatus(422)
        ->assertSee('Unsupported get request.', false);

    $this->postJson(route('admin.ads.connections.store'), ['account_id' => '12/../me'] + $form)->assertJsonValidationErrors('account_id');
    $this->postJson(route('admin.ads.connections.store'), ['access_token' => 'curto'] + $form)->assertJsonValidationErrors('access_token');
    $this->postJson(route('admin.ads.connections.store'), ['funnel_rule' => 'x'] + $form)->assertJsonValidationErrors('funnel_rule');

    expect(AdConnection::query()->where('account_id', ADS_ACCOUNT)->exists())->toBeFalse();
    Http::assertSentCount(1);
});

it('asks for a round, pauses and removes the account keeping its data', function () {
    $connection = adsConnection();
    DB::table('ad_insights_daily')->insert(['account_id' => ADS_ACCOUNT, 'date' => '2031-08-01', 'ad_id' => 'keep', 'platform' => 'facebook', 'spend' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs(getDefaultAdmin(), 'user');

    $this->postJson(route('admin.ads.connections.sync', $connection), ['days' => 180])->assertOk();
    $this->postJson(route('admin.ads.connections.sync', $connection), ['days' => 3])->assertOk();
    expect($connection->refresh()->requested_days)->toBe(180);

    $this->postJson(route('admin.ads.connections.sync', $connection), ['days' => 30])->assertStatus(422);

    $this->putJson(route('admin.ads.connections.update', $connection), ['is_active' => false, 'funnel_rule' => 'custom_conversion', 'account_id' => '1'])->assertOk();
    expect($connection->refresh()->is_active)->toBeFalse()
        ->and($connection->funnel_rule)->toBe('custom_conversion')
        ->and($connection->account_id)->toBe(ADS_ACCOUNT);

    $this->postJson(route('admin.ads.connections.sync', $connection), ['days' => 3])->assertStatus(422);

    $this->deleteJson(route('admin.ads.connections.destroy', $connection))->assertOk();

    expect(AdConnection::query()->find($connection->id))->toBeNull()
        ->and(storedAdRows())->toHaveCount(1);
});

it('keeps the accounts away from who only sees the reports', function () {
    $connection = adsConnection();
    $viewer = adsUser(['ads']);

    $this->actingAs($viewer, 'user');

    $this->get(route('admin.ads.index'))->assertOk()->assertDontSee('admin\/ads\/connections', false)->assertDontSee('admin/ads/connections', false);
    $this->get(route('admin.ads.connections.index'))->assertStatus(401);
    $this->getJson(route('admin.ads.connections.list'))->assertStatus(401);
    $this->postJson(route('admin.ads.connections.store'), [])->assertStatus(401);
    $this->postJson(route('admin.ads.connections.sync', $connection), ['days' => 3])->assertStatus(401);
    $this->putJson(route('admin.ads.connections.update', $connection), ['is_active' => false])->assertStatus(401);
    $this->deleteJson(route('admin.ads.connections.destroy', $connection))->assertStatus(401);
    $this->postJson(route('admin.ads.connections.facebook'), ['code' => 'code-from-the-popup'])->assertStatus(401);
    $this->postJson(route('admin.ads.connections.choose'), [])->assertStatus(401);

    expect($connection->refresh()->is_active)->toBeTrue();

    $this->actingAs(adsUser(['ads', 'ads.connections']), 'user')->get(route('admin.ads.connections.index'))->assertOk();
});

it('offers the Facebook login only when the installation is configured for it', function () {
    $this->actingAs(getDefaultAdmin(), 'user');
    config(['whatsapp.ads.config_id' => null]);

    expect($this->get(route('admin.ads.connections.index'))->assertOk()->viewData('login')['ready'])->toBeFalse();
    $this->postJson(route('admin.ads.connections.facebook'), ['code' => 'code-from-the-popup'])->assertStatus(422);

    configureAdsLogin();

    $page = $this->get(route('admin.ads.connections.index'))->assertOk()->assertDontSee('app-secret-for-tests');

    expect($page->viewData('login'))->toMatchArray(['ready' => true, 'appId' => '1111111111', 'configId' => '2222222222']);
    Http::assertNothingSent();
});

it('uses the own Meta app of the ads when it is set, leaving the WhatsApp secret alone', function () {
    configureAdsLogin();
    config(['whatsapp.ads.app_id' => '3333333333', 'whatsapp.ads.app_secret' => 'ads-secret-for-tests']);
    fakeMetaLogin([['account_id' => ADS_ACCOUNT, 'name' => 'Conta A']]);
    $this->actingAs(getDefaultAdmin(), 'user');

    $page = $this->get(route('admin.ads.connections.index'))->assertOk()->assertDontSee('ads-secret-for-tests');

    expect($page->viewData('login'))->toMatchArray(['ready' => true, 'appId' => '3333333333']);

    $this->postJson(route('admin.ads.connections.facebook'), ['code' => 'code-from-the-popup'])->assertOk();

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/oauth/access_token')
        && $request->data()['client_id'] === '3333333333'
        && $request->data()['client_secret'] === 'ads-secret-for-tests');
});

it('never mixes the two apps when only half of the ads pair is set', function (string $half) {
    configureAdsLogin();
    config([$half => '3333333333']);
    $this->actingAs(getDefaultAdmin(), 'user');

    expect($this->get(route('admin.ads.connections.index'))->assertOk()->viewData('login')['ready'])->toBeFalse();
    $this->postJson(route('admin.ads.connections.facebook'), ['code' => 'code-from-the-popup'])->assertStatus(422);

    Http::assertNothingSent();
})->with(['whatsapp.ads.app_id', 'whatsapp.ads.app_secret']);

it('connects the accounts ticked after the Facebook login, keeping the token on the server', function (string $edge) {
    configureAdsLogin();
    fakeMetaLogin([
        ['account_id' => ADS_ACCOUNT, 'name' => 'Conta A', 'currency' => 'BRL'],
        ['account_id' => ADS_OTHER, 'name' => 'Conta B', 'currency' => 'USD'],
    ], $edge);
    $this->actingAs(getDefaultAdmin(), 'user');

    $offer = $this->postJson(route('admin.ads.connections.facebook'), ['code' => 'code-from-the-popup'])->assertOk();

    expect($offer->getContent())->not->toContain(ADS_TOKEN)
        ->and($offer->json('accounts.*.account_id'))->toBe([ADS_ACCOUNT, ADS_OTHER])
        ->and(json_encode(session('ads.meta_login')))->not->toContain(ADS_TOKEN)
        ->and(AdConnection::query()->where('account_id', ADS_ACCOUNT)->exists())->toBeFalse();

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/oauth/access_token')
        && $request->data()['code'] === 'code-from-the-popup'
        && $request->data()['client_secret'] === 'app-secret-for-tests');

    $this->postJson(route('admin.ads.connections.choose'), ['account_ids' => ['999999999999'], 'funnel_rule' => 'objective'])->assertStatus(422);

    $done = $this->postJson(route('admin.ads.connections.choose'), ['account_ids' => [ADS_OTHER], 'funnel_rule' => 'custom_conversion'])->assertStatus(201);

    $connection = AdConnection::query()->where('account_id', ADS_OTHER)->firstOrFail();

    expect($done->getContent())->not->toContain(ADS_TOKEN)
        ->and($connection->name)->toBe('Conta B')
        ->and($connection->access_token)->toBe(ADS_TOKEN)
        ->and($connection->funnel_rule)->toBe('custom_conversion')
        ->and($connection->requested_days)->toBe(3)
        ->and(AdConnection::query()->where('account_id', ADS_ACCOUNT)->exists())->toBeFalse()
        ->and(session('ads.meta_login'))->toBeNull();

    // The login is spent: choosing again needs a new one.
    $this->postJson(route('admin.ads.connections.choose'), ['account_ids' => [ADS_ACCOUNT], 'funnel_rule' => 'objective'])->assertStatus(422);
})->with(['me/adaccounts', 'me/assigned_ad_accounts']);

it('forgets a Facebook login left waiting too long', function () {
    configureAdsLogin();
    fakeMetaLogin([['account_id' => ADS_ACCOUNT, 'name' => 'Conta A']]);
    $this->actingAs(getDefaultAdmin(), 'user');

    $this->postJson(route('admin.ads.connections.facebook'), ['code' => 'code-from-the-popup'])->assertOk();

    $this->travel(11)->minutes();

    $this->postJson(route('admin.ads.connections.choose'), ['account_ids' => [ADS_ACCOUNT], 'funnel_rule' => 'objective'])->assertStatus(422);

    expect(AdConnection::query()->where('account_id', ADS_ACCOUNT)->exists())->toBeFalse();
});

it('explains when Meta refuses the login or shares no account', function () {
    configureAdsLogin();
    $this->actingAs(getDefaultAdmin(), 'user');

    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['error' => ['message' => 'This authorization code has expired.', 'code' => 100]], 400)
        ->push(['access_token' => ADS_TOKEN])
        ->push(['data' => []])
        ->push(['data' => []]),
    ]);

    $this->postJson(route('admin.ads.connections.facebook'), ['code' => 'code-from-the-popup'])
        ->assertStatus(422)->assertSee('This authorization code has expired.', false);

    $this->postJson(route('admin.ads.connections.facebook'), ['code' => 'code-from-the-popup'])->assertStatus(422);

    expect(session('ads.meta_login'))->toBeNull();
});
