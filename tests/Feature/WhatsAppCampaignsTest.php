<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Webkul\Contact\Models\Person;
use Webkul\Lead\Models\Lead;
use Webkul\User\Models\User;
use Webkul\WhatsApp\Api\Models\ApiKey;
use Webkul\WhatsApp\Channels\Events\InboundMessage;
use Webkul\WhatsApp\Channels\Waha\WahaEventHandler;
use Webkul\WhatsApp\Jobs\SendWhatsAppMessage;
use Webkul\WhatsApp\Models\Campaign;
use Webkul\WhatsApp\Models\CampaignRecipient;
use Webkul\WhatsApp\Models\CampaignSend;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Models\OptOut;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Models\TemplateVariableMap;
use Webkul\WhatsApp\Support\Campaigns\Audience;
use Webkul\WhatsApp\Support\Campaigns\CampaignInbound;
use Webkul\WhatsApp\Support\Campaigns\CampaignNotDraft;
use Webkul\WhatsApp\Support\Campaigns\CampaignRunner;
use Webkul\WhatsApp\Support\Campaigns\CampaignSchema;
use Webkul\WhatsApp\Support\Campaigns\OptOuts;
use Webkul\WhatsApp\Support\LeadConversation;

uses(DatabaseTransactions::class);

/**
 * WhatsApp campaigns (Cloud API only): audience, engine, exits, permissions and the behaviour
 * before the migration. Needs a migrated and seeded database; Meta is never called.
 */
beforeEach(function () {
    test()->withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    Http::fake();
    Bus::fake([SendWhatsAppMessage::class]);
    CampaignSchema::flush();

    // Inside the default sending window (09:00 to 18:00, installation time zone).
    Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', config('app.timezone')));
});

afterEach(function () {
    Carbon::setTestNow();
    CampaignSchema::$tables = ['whatsapp_campaigns', 'whatsapp_campaign_recipients', 'whatsapp_campaign_sends', 'whatsapp_optouts'];
    CampaignSchema::flush();
});

/**
 * A fictitious mobile number: DDD + 9 + 8 digits (first one >= 6), without the country code.
 */
function cpPhone(string $ddd = '11'): string
{
    return $ddd.'9'.random_int(6, 9).str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT);
}

/**
 * @return array{id: int, open: int, won: int, lost: int}
 */
function cpPipeline(): array
{
    $id = DB::table('lead_pipelines')->insertGetId(['name' => 'Campanha teste '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    $stage = fn (string $code, int $order) => DB::table('lead_pipeline_stages')->insertGetId(['code' => $code, 'name' => ucfirst($code), 'lead_pipeline_id' => $id, 'sort_order' => $order]);

    return ['id' => $id, 'open' => $stage('new', 1), 'won' => $stage('won', 2), 'lost' => $stage('lost', 3)];
}

/**
 * @return array{lead: int, person: int}
 */
function cpLead(array $pipeline, array $options = []): array
{
    $personId = $options['person_id'] ?? DB::table('persons')->insertGetId([
        'name' => $options['name'] ?? 'Pessoa Teste '.uniqid(),
        'emails' => '[]',
        'contact_numbers' => array_key_exists('phone', $options)
            ? ($options['phone'] === null ? null : json_encode([['value' => $options['phone'], 'label' => 'work']]))
            : json_encode([['value' => cpPhone(), 'label' => 'work']]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $leadId = DB::table('leads')->insertGetId([
        'title' => 'Lead campanha '.uniqid(),
        'person_id' => $personId,
        'user_id' => $options['user_id'] ?? 1,
        'lead_pipeline_id' => $options['pipeline_id'] ?? $pipeline['id'],
        'lead_pipeline_stage_id' => $options['stage_id'] ?? $pipeline['lost'],
        'lost_reason' => $options['lost_reason'] ?? null,
        'lead_source_id' => $options['source_id'] ?? null,
        'status' => null,
        'created_at' => $options['created_at'] ?? now()->subDays(30),
        'updated_at' => now(),
    ]);

    foreach ($options['tags'] ?? [] as $tagId) {
        DB::table('lead_tags')->insert(['tag_id' => $tagId, 'lead_id' => $leadId]);
    }

    return ['lead' => $leadId, 'person' => $personId];
}

function cpSession(string $status = 'WORKING'): Session
{
    $session = Session::query()->forceCreate([
        'channel' => 'cloud',
        'name' => 'Numero campanha',
        'external_id' => 'cp-'.uniqid(),
        'status' => $status,
    ]);

    // The approved templates of the number, as the Meta API lists them.
    Cache::put('whatsapp.cloud.templates.'.$session->id, [
        ['name' => 'cp_oferta', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}, temos novidade.']]],
        ['name' => 'cp_lembrete', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Ainda tem interesse?']]],
        ['name' => 'cp_sem_mapa', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}, veja {{2}}.']]],
    ], 300);

    TemplateVariableMap::query()->updateOrCreate(
        ['template_name' => 'cp_oferta', 'template_language' => 'pt_BR'],
        ['sources' => ['contact_first_name']],
    );

    return $session;
}

function cpCampaign(Session $session, array $pipeline, array $overrides = []): Campaign
{
    return Campaign::query()->create(array_merge([
        'name' => 'Campanha teste',
        'session_id' => $session->id,
        'status' => 'draft',
        'filters' => ['pipeline_id' => $pipeline['id']],
        'exclude_active' => true,
        'steps' => [
            ['name' => 'cp_oferta', 'language' => 'pt_BR', 'body' => 'Oi {{1}}, temos novidade.', 'variables' => 1, 'delay_days' => 0],
            ['name' => 'cp_lembrete', 'language' => 'pt_BR', 'body' => 'Ainda tem interesse?', 'variables' => 0, 'delay_days' => 2],
        ],
        'daily_cap' => 40,
        'window_start' => '09:00',
        'window_end' => '18:00',
        'optout_text' => 'Não quero receber',
        'created_by' => 1,
    ], $overrides));
}

/**
 * Builds the audience (as the logged admin) and starts the campaign.
 */
function cpStart(Campaign $campaign): Campaign
{
    test()->actingAs(getDefaultAdmin(), 'user');
    (new Audience($campaign))->rebuild();

    $campaign->forceFill(['status' => 'running', 'started_at' => now()])->save();

    return $campaign;
}

function cpRun(): int
{
    return app(CampaignRunner::class)->run();
}

function cpInbound(Session $session, string $phone, string $body, bool $button = false): void
{
    app(WahaEventHandler::class)->handle(new InboundMessage(
        session: $session->external_id,
        chatId: $phone.'@c.us',
        phone: $phone,
        lid: null,
        contactName: 'Cliente',
        externalId: 'wamid.'.uniqid(),
        fromMe: false,
        source: 'cloud',
        type: 'text',
        body: $body,
        mediaPath: null,
        mediaMime: null,
        mediaFilename: null,
        sentAt: new DateTimeImmutable('@'.now()->getTimestamp()),
        channel: 'cloud',
        buttonReply: $button,
    ));
}

function cpUser(array $permissions, array $extra = []): User
{
    $roleId = DB::table('roles')->insertGetId([
        'name' => 'Campanhas '.uniqid(), 'description' => 'teste', 'permission_type' => 'custom',
        'permissions' => json_encode($permissions), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $id = DB::table('users')->insertGetId($extra + [
        'name' => 'Usuario Campanha', 'email' => 'cp-'.uniqid().'@example.test', 'password' => Hash::make('secret-123'),
        'status' => 1, 'role_id' => $roleId, 'view_permission' => 'global', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return User::query()->findOrFail($id);
}

// ---------------------------------------------------------------- audience

it('filters the audience by stage, tags, lost reasons, sources and DDD', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    $tag = DB::table('tags')->insertGetId(['name' => 'cp-tag-'.uniqid(), 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $source = DB::table('lead_sources')->insertGetId(['name' => 'cp-origem-'.uniqid(), 'created_at' => now(), 'updated_at' => now()]);

    $match = cpLead($pipeline, ['lost_reason' => '  Preço Alto ', 'tags' => [$tag], 'source_id' => $source, 'phone' => cpPhone('31')]);
    cpLead($pipeline, ['lost_reason' => 'Sumiu', 'tags' => [$tag], 'source_id' => $source, 'phone' => cpPhone('31')]);
    cpLead($pipeline, ['lost_reason' => 'preço alto', 'source_id' => $source, 'phone' => cpPhone('31')]);
    cpLead($pipeline, ['lost_reason' => 'preço alto', 'tags' => [$tag], 'phone' => cpPhone('31')]);
    cpLead($pipeline, ['lost_reason' => 'preço alto', 'tags' => [$tag], 'source_id' => $source, 'phone' => cpPhone('21')]);
    cpLead($pipeline, ['lost_reason' => 'preço alto', 'tags' => [$tag], 'source_id' => $source, 'stage_id' => $pipeline['open'], 'phone' => cpPhone('31')]);

    test()->actingAs(getDefaultAdmin(), 'user');

    $campaign = cpCampaign($session, $pipeline, ['exclude_active' => false, 'filters' => [
        'pipeline_id' => $pipeline['id'], 'stage_ids' => [$pipeline['lost']], 'tag_ids' => [$tag],
        'lost_reasons' => ['PREÇO ALTO'], 'source_ids' => [$source], 'ddd_mode' => 'only', 'ddds' => ['31'],
    ]]);

    $result = (new Audience($campaign))->compute();

    expect(collect($result['candidates'])->pluck('lead_id')->all())->toBe([$match['lead']]);

    $campaign->filters = ['pipeline_id' => $pipeline['id'], 'ddd_mode' => 'except', 'ddds' => ['31']];

    expect((new Audience($campaign))->compute()['stats']['eligible'])->toBe(1);
});

it('keeps one recipient per phone, with or without the ninth digit, using the most recent lead', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    $phone = cpPhone();
    $withoutNinth = substr($phone, 0, 2).substr($phone, 3);

    $old = cpLead($pipeline, ['phone' => $phone, 'created_at' => now()->subDays(60)]);
    $recent = cpLead($pipeline, ['person_id' => $old['person'], 'created_at' => now()->subDays(5)]);
    cpLead($pipeline, ['phone' => '+55 '.$withoutNinth, 'created_at' => now()->subDays(90)]);

    test()->actingAs(getDefaultAdmin(), 'user');
    $result = (new Audience(cpCampaign($session, $pipeline)))->compute();

    expect($result['candidates'])->toHaveCount(1)
        ->and($result['candidates'][0]['lead_id'])->toBe($recent['lead'])
        ->and($result['candidates'][0]['phone'])->toBe('55'.$phone);
});

it('excludes people for each reason and shows how many', function () {
    $pipeline = cpPipeline();
    $session = cpSession();

    cpLead($pipeline);
    cpLead($pipeline, ['phone' => null]);
    cpLead($pipeline, ['phone' => '123']);

    $optedOut = cpPhone();
    cpLead($pipeline, ['phone' => $optedOut]);
    OptOuts::add($optedOut, 'manual');

    $busyPhone = cpPhone();
    cpLead($pipeline, ['phone' => $busyPhone]);
    $other = Campaign::query()->create(['name' => 'Outra', 'session_id' => $session->id, 'status' => 'running', 'started_at' => now()]);
    CampaignRecipient::query()->create(['campaign_id' => $other->id, 'phone' => '55'.$busyPhone, 'status' => 'active', 'step' => 1]);

    // Another deal of the same person, open in another pipeline (or won), keeps them out.
    $withOpen = cpLead($pipeline);
    $anotherPipeline = cpPipeline();
    cpLead($anotherPipeline, ['person_id' => $withOpen['person'], 'stage_id' => $anotherPipeline['open']]);
    $withWon = cpLead($pipeline);
    cpLead($anotherPipeline, ['person_id' => $withWon['person'], 'stage_id' => $anotherPipeline['won']]);
    $withLost = cpLead($pipeline);
    cpLead($anotherPipeline, ['person_id' => $withLost['person'], 'stage_id' => $anotherPipeline['lost']]);

    test()->actingAs(getDefaultAdmin(), 'user');

    $stats = (new Audience(cpCampaign($session, $pipeline)))->compute()['stats'];

    expect($stats)->toMatchArray(['no_phone' => 2, 'opted_out' => 1, 'other_campaign' => 1, 'active_lead' => 2, 'eligible' => 2]);

    $stats = (new Audience(cpCampaign($session, $pipeline, ['exclude_active' => false])))->compute()['stats'];

    expect($stats)->toMatchArray(['active_lead' => 0, 'eligible' => 4]);
});

it('keeps manual removals when the audience is built again', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);
    cpLead($pipeline);

    test()->actingAs(getDefaultAdmin(), 'user');
    $campaign = cpCampaign($session, $pipeline);

    test()->postJson(route('admin.whatsapp.campaigns.audience', $campaign->id), ['filters' => ['pipeline_id' => $pipeline['id']]])
        ->assertOk()->assertJsonPath('data.eligible', 2);

    $removed = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();
    test()->postJson(route('admin.whatsapp.campaigns.recipients.remove', [$campaign->id, $removed->id]))->assertOk();

    cpLead($pipeline);

    test()->postJson(route('admin.whatsapp.campaigns.audience', $campaign->id), ['filters' => ['pipeline_id' => $pipeline['id']]])
        ->assertOk()->assertJsonPath('data.eligible', 2)->assertJsonPath('data.removed', 1);

    expect(CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('phone', $removed->phone)->value('status'))->toBe('removed');
});

it('only reaches the deals the user may see', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline, ['user_id' => 1]);

    $restricted = cpUser(['whatsapp', 'whatsapp.campaigns', 'whatsapp.campaigns.manage'], ['pipelines_restricted' => true]);
    test()->actingAs($restricted, 'user');
    expect((new Audience(cpCampaign($session, $pipeline)))->compute()['stats']['eligible'])->toBe(0);

    $own = cpUser(['whatsapp', 'whatsapp.campaigns'], ['view_permission' => 'individual']);
    cpLead($pipeline, ['user_id' => $own->id]);
    test()->actingAs($own, 'user');
    expect((new Audience(cpCampaign($session, $pipeline)))->compute()['stats']['eligible'])->toBe(1);
});

// ---------------------------------------------------------------- engine

it('sends the first message with the template variables and never the same step twice', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline, ['name' => 'Joana Silva']);

    $campaign = cpStart(cpCampaign($session, $pipeline));

    expect(cpRun())->toBe(1)->and(cpRun())->toBe(0);

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();
    $message = Message::query()->findOrFail(CampaignSend::query()->where('recipient_id', $recipient->id)->value('message_id'));

    expect($recipient->status)->toBe('active')
        ->and($recipient->step)->toBe(1)
        ->and($recipient->next_send_at->toDateString())->toBe(now()->addDays(2)->toDateString())
        ->and($message->source)->toBe('campaign')
        ->and($message->content)->toBe('Oi Joana, temos novidade.')
        ->and($message->template_payload['components'][0]['parameters'][0]['text'])->toBe('Joana')
        ->and(CampaignSend::query()->where('recipient_id', $recipient->id)->count())->toBe(1);

    Bus::assertDispatchedTimes(SendWhatsAppMessage::class, 1);
});

it('respects the per-run limit and the lowest daily cap of the number, over 24 rolling hours', function () {
    $pipeline = cpPipeline();
    $session = cpSession();

    foreach (range(1, 14) as $ignored) {
        cpLead($pipeline);
    }

    cpStart(cpCampaign($session, $pipeline, ['daily_cap' => 12]));

    expect(cpRun())->toBe(CampaignRunner::PER_RUN);

    // A second campaign on the same number, with a lower cap: 11 for both together (12 would allow 2 more).
    $secondPipeline = cpPipeline();
    cpLead($secondPipeline);
    cpLead($secondPipeline);
    cpStart(cpCampaign($session, $secondPipeline, ['daily_cap' => 11]));

    expect(cpRun())->toBe(1)
        ->and(cpRun())->toBe(0)
        ->and(CampaignRunner::sentInLastDay($session->id))->toBe(11);

    // Rolling 24 hours: at 09:30 the sends of yesterday 10:00 still count.
    Carbon::setTestNow(now()->addDay()->setTime(9, 30));
    expect(cpRun())->toBe(0);

    Carbon::setTestNow(now()->setTime(10, 30));
    expect(cpRun())->toBe(5);
});

it('sends only inside the window, read in the installation time zone', function () {
    $pipeline = cpPipeline();
    $session = cpSession();

    foreach (range(1, 3) as $ignored) {
        cpLead($pipeline);
    }

    // Plenty of cap left: only the window holds the messages back.
    Carbon::setTestNow(Carbon::parse('2026-12-09 19:00:00', 'America/Sao_Paulo'));
    cpStart(cpCampaign($session, $pipeline, ['daily_cap' => 40]));

    expect(cpRun())->toBe(0);

    // 11:30 UTC would be inside 09:00-18:00, but it is 08:30 in São Paulo.
    Carbon::setTestNow(Carbon::parse('2026-12-10 11:30:00', 'UTC'));
    expect(cpRun())->toBe(0);

    // 12:30 UTC = 09:30 in São Paulo.
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:30:00', 'UTC'));
    expect(cpRun())->toBe(3);
});

it('does not send from a paused or canceled campaign, nor from a number that is not connected', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));

    $campaign->update(['status' => 'paused']);
    expect(cpRun())->toBe(0);

    $campaign->update(['status' => 'canceled']);
    expect(cpRun())->toBe(0);

    $campaign->update(['status' => 'running']);
    $session->update(['status' => 'FAILED']);
    expect(cpRun())->toBe(0);

    $session->update(['status' => 'WORKING']);
    expect(cpRun())->toBe(2);
});

it('stops sending in the same pass when the campaign is canceled, and never overwrites the cancel', function () {
    $pipeline = cpPipeline();
    $session = cpSession();

    foreach (range(1, 4) as $ignored) {
        cpLead($pipeline);
    }

    $campaign = cpStart(cpCampaign($session, $pipeline));

    // Someone cancels on the screen right after the first message is created.
    Message::created(function () use ($campaign) {
        Campaign::query()->whereKey($campaign->id)->where('status', 'running')->update(['status' => 'canceled']);
    });

    expect(cpRun())->toBe(1);

    // Even with enough failures for an automatic pause, it stays canceled.
    Message::query()->where('source', 'campaign')->whereIn('conversation_id', Conversation::query()->where('session_id', $session->id)->select('id'))->update(['status' => 'failed']);
    CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('step', 0)->limit(3)->get()
        ->each(fn ($recipient) => CampaignSend::query()->create(['recipient_id' => $recipient->id, 'step' => 1]));

    cpRun();

    expect($campaign->fresh()->status)->toBe('canceled')
        ->and(CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('step', '>', 0)->count())->toBe(1);
});

it('sends the follow-up only to who did not reply, before the first messages', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    $quiet = cpLead($pipeline);
    $talker = cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    expect(cpRun())->toBe(2);

    // Someone new enters the audience later as "pending": the due follow-up goes first.
    $late = cpLead($pipeline);
    $latePhone = '55'.json_decode(DB::table('persons')->where('id', $late['person'])->value('contact_numbers'), true)[0]['value'];
    CampaignRecipient::query()->create(['campaign_id' => $campaign->id, 'phone' => $latePhone, 'person_id' => $late['person'], 'lead_id' => $late['lead'], 'status' => 'pending']);

    $talkerPhone = CampaignRecipient::query()->where('lead_id', $talker['lead'])->value('phone');
    Carbon::setTestNow(now()->addDay());
    cpInbound($session, $talkerPhone, 'Oi, quero saber mais');

    expect(CampaignRecipient::query()->where('lead_id', $talker['lead'])->value('status'))->toBe('replied');

    Carbon::setTestNow(now()->addDays(2));
    $campaign->update(['daily_cap' => 1]);

    expect(cpRun())->toBe(1);

    expect(CampaignRecipient::query()->where('lead_id', $quiet['lead'])->first())->step->toBe(2)->status->toBe('done')
        ->and(CampaignRecipient::query()->where('lead_id', $talker['lead'])->value('step'))->toBe(1)
        ->and(CampaignRecipient::query()->where('lead_id', $late['lead'])->value('step'))->toBe(0);
});

it('takes out who wrote before the first message', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    $lead = cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    $phone = CampaignRecipient::query()->where('campaign_id', $campaign->id)->value('phone');

    cpInbound($session, $phone, 'bom dia');

    expect(cpRun())->toBe(0)
        ->and(CampaignRecipient::query()->where('lead_id', $lead['lead'])->value('status'))->toBe('replied');
});

it('records the opt-out from the exit text and blocks campaigns and API follow-ups', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    cpRun();

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();
    cpInbound($session, $recipient->phone, '  nao QUERO   receber ', button: true);

    expect($recipient->fresh()->status)->toBe('opted_out')
        ->and(OptOut::query()->where('phone', $recipient->phone)->first())->source->toBe('button')->campaign_id->toBe($campaign->id);

    // A new campaign leaves them out.
    test()->actingAs(getDefaultAdmin(), 'user');
    expect((new Audience(cpCampaign($session, $pipeline)))->compute()['stats']['opted_out'])->toBe(1);

    // The API refuses an automatic follow-up, with a clear code.
    [, $token] = ApiKey::issue('campaign-optout-test', ['read', 'write'], null);
    $conversation = Conversation::query()->findOrFail($recipient->fresh()->conversation_id);
    $conversation->forceFill(['last_inbound_at' => now()])->save();

    test()->postJson("/api/v1/conversations/{$conversation->id}/send-text", ['text' => 'Oi', 'followup' => true], ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
        ->assertStatus(409)
        ->assertJsonPath('error', 'opted_out');
});

it('ignores the exit text from someone who never got a campaign message', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    $phone = CampaignRecipient::query()->where('campaign_id', $campaign->id)->value('phone');

    cpInbound($session, $phone, 'Não quero receber');

    expect(OptOut::query()->where('phone', $phone)->exists())->toBeFalse()
        ->and(CampaignRecipient::query()->where('campaign_id', $campaign->id)->value('status'))->toBe('replied');
});

it('stops the sequence when the team writes to the person', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    cpRun();

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();

    Carbon::setTestNow(now()->addHour());
    Message::query()->create([
        'conversation_id' => $recipient->conversation_id, 'direction' => 'outbound', 'status' => 'sent',
        'source' => 'app', 'content' => 'Oi! Vi que você se interessou.', 'message_type' => 'text',
    ]);

    Carbon::setTestNow(now()->addDays(2));

    expect(cpRun())->toBe(0)
        ->and($recipient->fresh()->status)->toBe('handled');
});

it('fails the person, never sending an empty variable', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    TemplateVariableMap::query()->updateOrCreate(['template_name' => 'cp_oferta', 'template_language' => 'pt_BR'], ['sources' => ['appointment_date']]);

    $campaign = cpStart(cpCampaign($session, $pipeline));

    expect(cpRun())->toBe(0);

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();

    expect($recipient->status)->toBe('failed')
        ->and($recipient->error)->toContain('{{1}}')
        ->and(Message::query()->where('source', 'campaign')->whereIn('conversation_id', Conversation::query()->where('session_id', $session->id)->select('id'))->count())->toBe(0);

    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('ends the sequence of a failed send and pauses the campaign after 3 failures', function () {
    $pipeline = cpPipeline();
    $session = cpSession();

    foreach (range(1, 5) as $ignored) {
        cpLead($pipeline);
    }

    $campaign = cpStart(cpCampaign($session, $pipeline, ['daily_cap' => 3]));
    expect(cpRun())->toBe(3);

    // The status webhook fails the three messages.
    Message::query()->whereIn('id', CampaignSend::query()->select('message_id'))->whereIn('conversation_id', Conversation::query()->where('session_id', $session->id)->select('id'))
        ->update(['status' => 'failed', 'error' => 'Número sem WhatsApp']);

    cpRun();

    expect($campaign->fresh())->status->toBe('paused')->pause_reason->not->toBeNull()
        ->and(CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', 'failed')->count())->toBe(3)
        ->and(CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', 'failed')->value('error'))->toBe('Número sem WhatsApp');

    // Resuming only looks at the sends after the resume.
    Carbon::setTestNow(now()->addHour());
    test()->actingAs(getDefaultAdmin(), 'user')->postJson(route('admin.whatsapp.campaigns.resume', $campaign->id))->assertOk();
    Carbon::setTestNow(now()->addDay());

    expect(cpRun())->toBe(2)->and($campaign->fresh()->status)->toBe('running');
});

it('finishes the campaign when nobody is left in the sequence', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline, ['steps' => [
        ['name' => 'cp_lembrete', 'language' => 'pt_BR', 'body' => 'Ainda tem interesse?', 'variables' => 0, 'delay_days' => 0],
    ]]));

    expect(cpRun())->toBe(1);

    expect($campaign->fresh())->status->toBe('done')->finished_at->not->toBeNull()
        ->and(CampaignRecipient::query()->where('campaign_id', $campaign->id)->value('status'))->toBe('done');
});

it('runs from the scheduler command', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);
    cpStart(cpCampaign($session, $pipeline));

    expect(Artisan::call('whatsapp:run-campaigns'))->toBe(0)
        ->and(Artisan::output())->toContain('1 campaign message(s) released.');
});

it('records the opt-out of someone who replied before, also from a canceled campaign', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    cpRun();

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();

    cpInbound($session, $recipient->phone, 'Quanto custa?');
    expect($recipient->fresh()->status)->toBe('replied');

    $campaign->update(['status' => 'canceled']);
    cpInbound($session, $recipient->phone, 'Não quero receber', button: true);

    expect($recipient->fresh()->status)->toBe('opted_out')
        ->and(OptOut::query()->where('phone', $recipient->phone)->value('campaign_id'))->toBe($campaign->id);
});

it('never sends to a phone other than the one chosen for the audience', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    $lead = cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));

    // The lead is already linked to a chat on another phone.
    $other = '55'.cpPhone('21');
    Conversation::query()->forceCreate([
        'session_id' => $session->id, 'chat_id' => $other.'@c.us', 'contact_phone' => $other, 'canal_origem' => 'cloud',
        'lead_id' => $lead['lead'], 'status' => 'open',
    ]);

    expect(cpRun())->toBe(0);

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();

    expect($recipient->status)->toBe('failed')
        ->and($recipient->error)->toContain($other)
        ->and(CampaignRunner::sentInLastDay($session->id))->toBe(0);

    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('takes a reply in the chat the campaign wrote in into account', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    cpRun();

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();

    // A reply stored straight in the campaign chat (another phone format, no webhook hook).
    Conversation::query()->whereKey($recipient->conversation_id)->update(['contact_phone' => 'lid-'.uniqid()]);
    Carbon::setTestNow(now()->addHour());
    Message::query()->create(['conversation_id' => $recipient->conversation_id, 'direction' => 'inbound', 'status' => 'received', 'content' => 'oi', 'message_type' => 'text']);

    Carbon::setTestNow(now()->addDays(2));

    expect(cpRun())->toBe(0)
        ->and($recipient->fresh()->status)->toBe('replied');
});

it('counts a message written in the Inbox (source crm) as the team taking over', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    cpRun();

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();

    Carbon::setTestNow(now()->addHour());
    Message::query()->create(['conversation_id' => $recipient->conversation_id, 'direction' => 'outbound', 'status' => 'sent', 'source' => 'crm', 'content' => 'Posso ajudar?', 'message_type' => 'text']);

    Carbon::setTestNow(now()->addDays(2));

    expect(cpRun())->toBe(0)
        ->and($recipient->fresh()->status)->toBe('handled');
});

it('takes out who has the card moved or another open deal after the start', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    $moved = cpLead($pipeline);
    $withDeal = cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));

    // The card is reopened; the other person gets an open deal dated before the start.
    DB::table('leads')->where('id', $moved['lead'])->update(['lead_pipeline_stage_id' => $pipeline['open']]);
    cpLead($pipeline, ['person_id' => $withDeal['person'], 'stage_id' => $pipeline['open'], 'created_at' => now()->subDays(90)]);

    expect(cpRun())->toBe(0);

    expect(CampaignRecipient::query()->where('lead_id', $moved['lead'])->first())->status->toBe('handled')->error->toBe(trans('whatsapp::app.campaigns.errors.card_moved'))
        ->and(CampaignRecipient::query()->where('lead_id', $withDeal['lead'])->first())->status->toBe('handled')->error->toBe(trans('whatsapp::app.campaigns.errors.new_deal'));
});

it('pauses after a few people with a variable that never resolves, without using the daily cap', function () {
    $pipeline = cpPipeline();
    $session = cpSession();

    foreach (range(1, 6) as $ignored) {
        cpLead($pipeline);
    }

    TemplateVariableMap::query()->updateOrCreate(['template_name' => 'cp_oferta', 'template_language' => 'pt_BR'], ['sources' => ['appointment_date']]);

    $campaign = cpStart(cpCampaign($session, $pipeline));

    expect(cpRun())->toBe(0)
        ->and($campaign->fresh()->status)->toBe('paused')
        ->and(CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', 'failed')->count())->toBe(CampaignRunner::FAILURE_LIMIT)
        ->and(CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', 'pending')->count())->toBe(6 - CampaignRunner::FAILURE_LIMIT)
        ->and(CampaignRunner::sentInLastDay($session->id))->toBe(0);
});

it('ends the sequence of the person on an unexpected error after the claim', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline));

    Message::creating(function () {
        throw new LogicException('disco cheio');
    });

    expect(cpRun())->toBe(0);

    $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->first();

    expect($recipient->status)->toBe('failed')
        ->and($recipient->error)->toContain('disco cheio')
        ->and(CampaignSend::query()->where('recipient_id', $recipient->id)->value('message_id'))->toBeNull()
        ->and(cpRun())->toBe(0);
});

it('does not run two passes at the same time', function () {
    $lock = Cache::lock('whatsapp:run-campaigns', 600);
    $lock->get();

    Artisan::call('whatsapp:run-campaigns');
    expect(Artisan::output())->toContain('Another campaign pass is still running.');

    $lock->release();
});

it('does not reconcile old finished sends every minute', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    $campaign = cpStart(cpCampaign($session, $pipeline, ['steps' => [
        ['name' => 'cp_lembrete', 'language' => 'pt_BR', 'body' => 'Ainda tem interesse?', 'variables' => 0, 'delay_days' => 0],
    ]]));
    cpRun();

    Carbon::setTestNow(now()->addDays(5));
    Message::query()->whereIn('id', CampaignSend::query()->select('message_id'))->where('source', 'campaign')->update(['status' => 'failed']);
    cpRun();

    expect(CampaignRecipient::query()->where('campaign_id', $campaign->id)->value('status'))->toBe('done');
});

it('adds the country code to a number of DDD 55', function () {
    $lead = new Lead;
    $lead->setRelation('person', new Person(['contact_numbers' => [['value' => '(55) 99988-7766', 'label' => 'work']]]));

    expect(LeadConversation::phoneOf($lead))->toBe('5555999887766');

    $lead->setRelation('person', new Person(['contact_numbers' => [['value' => '+55 55 99988-7766', 'label' => 'work']]]));

    expect(LeadConversation::phoneOf($lead))->toBe('5555999887766');
});

// ---------------------------------------------------------------- screens and permissions

it('starts a draft only with the confirmed audience and mapped templates', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);
    cpLead($pipeline);

    test()->actingAs(getDefaultAdmin(), 'user');

    $id = test()->postJson(route('admin.whatsapp.campaigns.store'), [
        'name' => 'Reativação', 'session_id' => $session->id, 'filters' => ['pipeline_id' => $pipeline['id']], 'exclude_active' => true,
        'steps' => [['name' => 'cp_sem_mapa', 'language' => 'pt_BR'], ['name' => 'cp_lembrete', 'language' => 'pt_BR', 'delay_days' => 3]],
        'daily_cap' => 40, 'window_start' => '09:00', 'window_end' => '18:00', 'optout_text' => 'Não quero receber',
    ])->assertCreated()->json('data.id');

    test()->postJson(route('admin.whatsapp.campaigns.start', $id), ['expected' => 2])->assertStatus(422);

    test()->putJson(route('admin.whatsapp.campaigns.update', $id), [
        'name' => 'Reativação', 'session_id' => $session->id, 'filters' => ['pipeline_id' => $pipeline['id']],
        'steps' => [['name' => 'cp_oferta', 'language' => 'pt_BR'], ['name' => 'cp_lembrete', 'language' => 'pt_BR', 'delay_days' => 3]],
        'daily_cap' => 40, 'window_start' => '09:00', 'window_end' => '18:00', 'optout_text' => 'Não quero receber',
    ])->assertOk();

    test()->postJson(route('admin.whatsapp.campaigns.start', $id), ['expected' => 5])->assertStatus(409)->assertJsonPath('audience.eligible', 2);
    test()->postJson(route('admin.whatsapp.campaigns.start', $id), ['expected' => 2])->assertOk()->assertJsonPath('data.status', 'running');

    $campaign = Campaign::query()->findOrFail($id);

    expect($campaign->steps[0]['body'])->toBe('Oi {{1}}, temos novidade.')
        ->and($campaign->steps[1]['delay_days'])->toBe(3)
        ->and($campaign->started_at)->not->toBeNull();

    test()->get(route('admin.whatsapp.campaigns.show', $id))->assertOk()->assertSee('v-whatsapp-campaign-detail', false);
    test()->getJson(route('admin.whatsapp.campaigns.data', $id))->assertOk()->assertJsonPath('data.campaign.people', 2);
    test()->postJson(route('admin.whatsapp.campaigns.pause', $id))->assertOk()->assertJsonPath('data.status', 'paused');
    test()->postJson(route('admin.whatsapp.campaigns.cancel', $id))->assertOk()->assertJsonPath('data.status', 'canceled');
    test()->putJson(route('admin.whatsapp.campaigns.update', $id), ['name' => 'x'])->assertStatus(409);
});

it('renders the screens for the admin', function () {
    test()->actingAs(getDefaultAdmin(), 'user');

    test()->get(route('admin.whatsapp.campaigns.index'))->assertOk()->assertSee('v-whatsapp-campaigns', false);
    test()->get(route('admin.whatsapp.campaigns.create'))->assertOk()->assertSee('v-whatsapp-campaign-editor', false);
    test()->get(route('admin.whatsapp.campaigns.optouts.index'))->assertOk()->assertSee('v-whatsapp-optouts', false);
    test()->get(route('admin.whatsapp.inbox.index'))->assertOk()->assertSee(route('admin.whatsapp.campaigns.index'), false);
});

it('follows the campaign permissions', function () {
    $session = cpSession();
    $campaign = cpCampaign($session, cpPipeline());

    $nobody = cpUser(['whatsapp']);
    test()->actingAs($nobody, 'user')->get(route('admin.whatsapp.campaigns.index'))->assertStatus(401);

    $viewer = cpUser(['whatsapp', 'whatsapp.campaigns']);
    test()->actingAs($viewer, 'user')->getJson(route('admin.whatsapp.campaigns.list'))->assertOk();
    test()->actingAs($viewer, 'user')->postJson(route('admin.whatsapp.campaigns.audience', $campaign->id))->assertStatus(401);
    test()->actingAs($viewer, 'user')->postJson(route('admin.whatsapp.campaigns.optouts.store'), ['phone' => cpPhone()])->assertStatus(401);

    $optouts = cpUser(['whatsapp', 'whatsapp.campaigns', 'whatsapp.campaigns.optouts']);
    $id = test()->actingAs($optouts, 'user')->postJson(route('admin.whatsapp.campaigns.optouts.store'), ['phone' => '(11) 98877-6655'])->assertCreated()->json('data.id');
    expect(OptOut::query()->findOrFail($id)->phone)->toBe('5511988776655');
    test()->actingAs($optouts, 'user')->postJson(route('admin.whatsapp.campaigns.optouts.store'), ['phone' => '123'])->assertStatus(422);
    test()->actingAs($optouts, 'user')->deleteJson(route('admin.whatsapp.campaigns.optouts.delete', $id))->assertOk();

    // A user restricted to other numbers does not see the campaigns of this one.
    $otherNumber = cpUser(['whatsapp', 'whatsapp.campaigns'], ['whatsapp_restricted' => true]);
    test()->actingAs($otherNumber, 'user')->get(route('admin.whatsapp.campaigns.show', $campaign->id))->assertNotFound();
});

it('refuses a sending window that ends before it starts', function () {
    test()->actingAs(getDefaultAdmin(), 'user');

    test()->postJson(route('admin.whatsapp.campaigns.store'), [
        'name' => 'Janela', 'daily_cap' => 40, 'window_start' => '18:00', 'window_end' => '09:00', 'optout_text' => 'Não quero receber',
    ])->assertStatus(422)->assertJsonPath('errors.window_end.0', trans('whatsapp::app.campaigns.errors.window_order'));
});

it('never rebuilds the audience of a campaign that stopped being a draft', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    cpLead($pipeline);

    test()->actingAs(getDefaultAdmin(), 'user');
    $campaign = cpCampaign($session, $pipeline);
    (new Audience($campaign))->rebuild();
    $before = CampaignRecipient::query()->where('campaign_id', $campaign->id)->pluck('id')->all();

    // Another request started it in the meantime: this copy still says "draft".
    Campaign::query()->whereKey($campaign->id)->update(['status' => 'running', 'started_at' => now()]);
    cpLead($pipeline);

    expect(fn () => (new Audience($campaign))->rebuild())->toThrow(CampaignNotDraft::class)
        ->and(CampaignRecipient::query()->where('campaign_id', $campaign->id)->pluck('id')->all())->toBe($before);

    test()->postJson(route('admin.whatsapp.campaigns.start', $campaign->id), ['expected' => 1])->assertStatus(409);
});

it('shows only the people of the deals the user may see, and drafts without a number only to managers', function () {
    $pipeline = cpPipeline();
    $session = cpSession();
    $viewer = cpUser(['whatsapp', 'whatsapp.campaigns'], ['view_permission' => 'individual']);

    $own = cpLead($pipeline, ['user_id' => $viewer->id]);
    cpLead($pipeline, ['user_id' => 1]);

    $campaign = cpStart(cpCampaign($session, $pipeline));
    $draft = Campaign::query()->create(['name' => 'Sem número', 'status' => 'draft']);

    test()->actingAs($viewer, 'user');

    test()->getJson(route('admin.whatsapp.campaigns.recipients', $campaign->id))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.lead_id', $own['lead']);

    expect(collect(test()->getJson(route('admin.whatsapp.campaigns.list'))->json('data'))->pluck('id')->all())
        ->toContain($campaign->id)->not->toContain($draft->id);

    test()->actingAs(getDefaultAdmin(), 'user');
    expect(collect(test()->getJson(route('admin.whatsapp.campaigns.list'))->json('data'))->pluck('id')->all())->toContain($draft->id);
});

it('remembers that the campaign tables exist and skips groups before any query', function () {
    expect(CampaignSchema::ready())->toBeTrue()
        ->and(Cache::get(CampaignSchema::CACHE_KEY))->not->toBeNull();

    // A new process (flag cleared) answers from the cache, without asking the database.
    (new ReflectionProperty(CampaignSchema::class, 'ready'))->setValue(null, false);

    DB::enableQueryLog();
    expect(CampaignSchema::ready())->toBeTrue()->and(DB::getQueryLog())->toBe([]);

    // A group chat: nothing about campaigns is looked up.
    CampaignInbound::handle(
        new Conversation(['contact_phone' => '120363000000000001']),
        new Message(['direction' => 'inbound', 'content' => 'Não quero receber']),
    );

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn ($query) => str_contains($query, 'whatsapp_campaign')))->toBeEmpty();
    DB::disableQueryLog();
});

// ---------------------------------------------------------------- before the migration

it('keeps everything working while the campaign tables do not exist', function () {
    CampaignSchema::$tables = ['whatsapp_campaigns_not_migrated'];
    CampaignSchema::flush();

    test()->actingAs(getDefaultAdmin(), 'user');

    test()->get(route('admin.whatsapp.campaigns.index'))->assertOk()->assertSee(trans('whatsapp::app.campaigns.missing_title'));
    test()->get(route('admin.whatsapp.campaigns.optouts.index'))->assertOk()->assertSee(trans('whatsapp::app.campaigns.missing_title'));
    test()->getJson(route('admin.whatsapp.campaigns.list'))->assertStatus(503);

    expect(Artisan::call('whatsapp:run-campaigns'))->toBe(0)
        ->and(cpRun())->toBe(0)
        ->and(OptOuts::has('11988776655'))->toBeFalse();

    // A message still arrives and is stored.
    $session = cpSession();
    $phone = '55'.cpPhone();
    cpInbound($session, $phone, 'Não quero receber');

    expect(Message::query()->whereIn('conversation_id', Conversation::query()->where('session_id', $session->id)->select('id'))->count())->toBe(1);
});
