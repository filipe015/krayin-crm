<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Webkul\Lead\Models\Pipeline;
use Webkul\User\Models\User;
use Webkul\WhatsApp\Models\Conversation;

uses(DatabaseTransactions::class);

/** WHATSAPP_HUB: the WhatsApp area with its own menu, and the lead source in the side panel. All data is fake. */
beforeEach(function () {
    config(['whatsapp.hub' => true, 'automations.enabled' => true]);

    $this->sessionId = DB::table('whatsapp_sessions')->insertGetId(['name' => 'ZZ Recepção', 'channel' => 'waha', 'external_id' => 'zz-hub', 'status' => 'WORKING', 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs(getDefaultAdmin(), 'user');
});

function zzHubConversation(array $data = []): Conversation
{
    static $n = 0;
    $n++;

    return Conversation::query()->create($data + [
        'session_id' => test()->sessionId, 'chat_id' => "zz-hub-$n@c.us", 'canal_origem' => 'waha', 'external_conversation_id' => "zz-hub-$n",
        'contact_phone' => '55619000001'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'contact_name' => "ZZ Contato $n", 'status' => 'open', 'last_message_at' => now(),
    ]);
}

function zzHubLead(array $data = []): int
{
    $pipeline = Pipeline::query()->with('stages')->first();

    return DB::table('leads')->insertGetId($data + [
        'title' => 'ZZ Lead', 'user_id' => getDefaultAdmin()->id, 'lead_pipeline_id' => $pipeline->id,
        'lead_pipeline_stage_id' => $pipeline->stages->first()->id, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function zzHubField(string $code, string $name, int $leadId, string $value): void
{
    $id = DB::table('attributes')->where('entity_type', 'leads')->where('code', $code)->value('id')
        ?? DB::table('attributes')->insertGetId(['code' => $code, 'name' => $name, 'type' => 'text', 'entity_type' => 'leads', 'is_user_defined' => 1, 'created_at' => now(), 'updated_at' => now()]);

    DB::table('attribute_values')->insert(['entity_type' => 'leads', 'entity_id' => $leadId, 'attribute_id' => $id, 'text_value' => $value]);
}

it('shows the WhatsApp menu on its screens only when turned on', function (string $route) {
    $this->get(route($route))->assertOk()->assertSee('wa-hub-nav', false)->assertSee(route('admin.whatsapp.campaigns.index'), false);

    config(['whatsapp.hub' => false]);

    $this->get(route($route))->assertOk()->assertDontSee('wa-hub', false);
})->with([
    'admin.whatsapp.inbox.index', 'admin.whatsapp.quick-replies.index', 'admin.whatsapp.templates.index',
    'admin.whatsapp.campaigns.index', 'admin.whatsapp.connections.index', 'admin.ai-agent.index', 'admin.automations.index',
]);

it('leaves out of the menu what the person or the installation does not have', function () {
    $link = 'href="'.route('admin.automations.index').'"'."\n                    class=\"wa-hub-link";

    $this->get(route('admin.whatsapp.inbox.index'))->assertSee($link, false);

    config(['automations.enabled' => false]);

    $this->get(route('admin.whatsapp.inbox.index'))->assertOk()->assertSee('wa-hub-nav', false)->assertDontSee($link, false);

    $roleId = DB::table('roles')->insertGetId(['name' => 'ZZ So conversa', 'permission_type' => 'custom', 'permissions' => json_encode(['whatsapp']), 'created_at' => now(), 'updated_at' => now()]);
    $userId = DB::table('users')->insertGetId(['name' => 'ZZ So conversa', 'email' => 'zz-hub-menu@example.test', 'password' => bcrypt(Str::random(20)), 'status' => 1, 'role_id' => $roleId, 'view_permission' => 'global', 'created_at' => now(), 'updated_at' => now()]);

    $html = $this->actingAs(User::find($userId), 'user')->get(route('admin.whatsapp.inbox.index'))->assertOk()->getContent();

    expect(substr_count($html, 'class="wa-hub-link'))->toBe(1);
});

it('counts the conversations of each tab, and only when turned on', function () {
    $url = route('admin.whatsapp.inbox.conversations');
    $before = $this->getJson($url)->assertOk()->json('tab_counts');

    zzHubConversation();
    zzHubConversation(['assigned_user_id' => getDefaultAdmin()->id]);
    zzHubConversation(['status' => 'closed']);

    $after = $this->getJson($url)->assertOk()->json('tab_counts');

    expect($after)->toBe([
        'queue' => $before['queue'] + 1, 'mine' => $before['mine'] + 1, 'all' => $before['all'] + 2, 'closed' => $before['closed'] + 1,
    ]);

    config(['whatsapp.hub' => false]);

    expect($this->getJson($url)->assertOk()->json('tab_counts'))->toBeNull();
});

it('sorts by who has been waiting the longest', function () {
    $read = zzHubConversation(['last_message_at' => now()->subDays(3)]);
    $new = zzHubConversation(['last_message_at' => now()->subHour()]);
    $old = zzHubConversation(['last_message_at' => now()->subDay()]);

    foreach ([$new, $old] as $conversation) {
        DB::table('whatsapp_messages')->insert(['conversation_id' => $conversation->id, 'direction' => 'inbound', 'external_message_id' => 'zz-'.$conversation->id, 'message_type' => 'text', 'content' => 'Oi', 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
    }

    $ids = fn (array $query) => collect($this->getJson(route('admin.whatsapp.inbox.conversations', $query + ['session_id' => $this->sessionId]))->assertOk()->json('data'))->pluck('id')->all();

    expect($ids(['sort' => 'waiting']))->toBe([$old->id, $new->id, $read->id])
        ->and($ids([]))->toBe([$new->id, $old->id, $read->id]);
});

it('reads the UTMs from the lead fields and falls back to the description', function () {
    $leadId = zzHubLead(['description' => "Lead do site\nUTM source: google\nUTM campaign: campanha-descricao\nUTM term: -"]);

    zzHubField('utm_campaign', 'UTM Campaign', $leadId, 'campanha-campo');
    zzHubField('utm_content', 'UTM Content', $leadId, 'video-2');

    $conversation = zzHubConversation(['lead_id' => $leadId]);

    $this->getJson(route('admin.whatsapp.inbox.origin', $conversation->id))->assertOk()->assertExactJson(['data' => [
        'utm' => ['utm_source' => 'google', 'utm_campaign' => 'campanha-campo', 'utm_content' => 'video-2'],
        'ad' => null,
    ]]);
});

it('names the campaign, ad set and ad of a click-to-WhatsApp conversation, even without a lead', function () {
    foreach (['2026-12-01' => 'nome antigo', '2026-12-02' => 'nome atual'] as $date => $name) {
        DB::table('ad_insights_daily')->insert(['account_id' => 'zz', 'date' => $date, 'ad_id' => 'zz-ad-1', 'campaign_name' => $name, 'adset_name' => 'conjunto', 'ad_name' => 'imagem-1', 'created_at' => now(), 'updated_at' => now()]);
    }

    $conversation = zzHubConversation(['ad_source_id' => 'zz-ad-1', 'ad_captured_at' => now()]);

    $this->getJson(route('admin.whatsapp.inbox.origin', $conversation->id))->assertOk()->assertExactJson(['data' => [
        'utm' => [], 'ad' => ['campaign' => 'nome atual', 'adset' => 'conjunto', 'ad' => 'imagem-1'],
    ]]);
});

it('does not reveal the origin of a conversation the user cannot see', function () {
    $conversation = zzHubConversation(['lead_id' => zzHubLead()]);

    $roleId = DB::table('roles')->insertGetId(['name' => 'ZZ Atendente', 'permission_type' => 'custom', 'permissions' => json_encode(['whatsapp']), 'created_at' => now(), 'updated_at' => now()]);
    $userId = DB::table('users')->insertGetId(['name' => 'ZZ Atendente', 'email' => 'zz-hub@example.test', 'password' => bcrypt(Str::random(20)), 'status' => 1, 'role_id' => $roleId, 'view_permission' => 'individual', 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs(User::find($userId), 'user')
        ->getJson(route('admin.whatsapp.inbox.origin', $conversation->id))->assertNotFound();
});
