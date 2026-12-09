<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Webkul\WhatsApp\Models\AdConnection;

uses(DatabaseTransactions::class);

/**
 * Anúncios narrowed to one ad account (the account selector).
 */
function accountRow(string $account, string $date, float $spend, string $id): void
{
    DB::table('ad_insights_daily')->insert(['account_id' => $account, 'date' => $date, 'ad_id' => $id, 'platform' => 'facebook', 'campaign_name' => 'Campanha '.$account, 'spend' => $spend, 'created_at' => now(), 'updated_at' => now()]);
}

it('sums every account by default and only the chosen one when asked', function () {
    accountRow('acc-one', '2032-03-10', 100, 'x1');
    accountRow('acc-two', '2032-03-10', 40, 'x2');

    $admin = getDefaultAdmin();
    $period = ['start' => '2032-03-01', 'end' => '2032-03-31'];

    expect(test()->actingAs($admin)->getJson(route('admin.ads.overview', $period))->json('summary.spend'))->toEqual(140)
        ->and(test()->actingAs($admin)->getJson(route('admin.ads.overview', $period + ['account_id' => 'acc-one']))->json('summary.spend'))->toEqual(100)
        ->and(test()->actingAs($admin)->getJson(route('admin.ads.overview', $period + ['account_id' => 'acc-two']))->json('summary.spend'))->toEqual(40)
        ->and(test()->actingAs($admin)->getJson(route('admin.ads.overview', $period + ['account_id' => 'acc-none']))->json('summary.spend'))->toEqual(0);
});

it('narrows the month view and the performance report to the account too', function () {
    accountRow('acc-one', '2032-04-10', 100, 'y1');
    accountRow('acc-two', '2032-04-10', 40, 'y2');

    $admin = getDefaultAdmin();

    expect(test()->actingAs($admin)->getJson(route('admin.ads.overview', ['month' => '2032-04', 'account_id' => 'acc-two']))->json('summary.spend'))->toEqual(40);

    $rows = test()->actingAs($admin)
        ->getJson(route('admin.ads.data', ['start' => '2032-04-01', 'end' => '2032-04-30', 'account_id' => 'acc-one']))
        ->assertOk()
        ->json('rows');

    expect(collect($rows)->pluck('campaign')->all())->toBe(['Campanha acc-one']);
});

it('lists the accounts on the screen: connected ones by name, the others by id', function () {
    accountRow('acc-one', '2032-05-10', 100, 'z1');
    accountRow('acc-two', '2032-05-10', 40, 'z2');
    AdConnection::query()->create(['account_id' => 'acc-one', 'name' => 'Conta Um', 'access_token' => 'token', 'funnel_rule' => 'objective', 'is_active' => true]);

    $accounts = test()->actingAs(getDefaultAdmin())->get(route('admin.ads.index'))->assertOk()->viewData('accounts');
    $byId = collect($accounts)->pluck('name', 'id');

    expect($byId['acc-one'])->toBe('Conta Um')->and($byId['acc-two'])->toBe('act_acc-two');
});
