<?php

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Webkul\Automations\Models\AutomationRule;
use Webkul\Automations\Models\AutomationRun;
use Webkul\Automations\Models\AutomationWait;
use Webkul\Automations\Support\AutomationContext;
use Webkul\Automations\Support\Engine;
use Webkul\Automations\Support\FlowGraph;
use Webkul\Automations\Support\FlowValidator;
use Webkul\Automations\Support\Recipes;
use Webkul\Automations\Support\RuleValidator;
use Webkul\Lead\Models\Lead;
use Webkul\Lead\Models\Pipeline;
use Webkul\User\Models\User;
use Webkul\WhatsApp\Jobs\SendWhatsAppMessage;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Models\TemplateVariableMap;
use Webkul\WhatsApp\Support\Campaigns\CampaignInbound;
use Webkul\WhatsApp\Support\Campaigns\CampaignPhone;
use Webkul\WhatsApp\Support\Campaigns\CampaignSchema;
use Webkul\WhatsApp\Support\Campaigns\OptOuts;
use Webkul\WhatsApp\Support\LeadConversation;

uses(DatabaseTransactions::class);

/**
 * "Enviar modelo de WhatsApp ao lead" (send_whatsapp_template) and "Cancelar se o lead responder no
 * WhatsApp" (cancel_on_reply) of the Esperar block. The Meta is never called: the approved templates
 * of the number are put in the cache, like the campaign tests do.
 */
beforeEach(function () {
    config(['automations.enabled' => true, 'automations.max_depth' => 3, 'automations.max_nodes' => 30, 'automations.max_wait_days' => 30, 'automations.max_pending_waits' => 10000, 'automations.whatsapp_daily_per_lead' => 2]);
    app()->setLocale('pt_BR');
    AutomationContext::reset();
    // The templates of a number are cached by its id: a cache that outlives the test (file) could
    // hand a number the list of another one from an earlier run.
    config(['cache.default' => 'array']);
    Http::preventStrayRequests();
    Http::fake();
    Bus::fake([SendWhatsAppMessage::class]);
    CampaignSchema::flush();
    Carbon::setTestNow(Carbon::parse('2026-11-20 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A fictitious mobile number: DDD + 9 + 8 digits (first one >= 6), without the country code. */
function awaPhone(): string
{
    return '11'.'9'.random_int(6, 9).str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT);
}

function awaPipeline(): array
{
    $pipelineId = DB::table('lead_pipelines')->insertGetId(['name' => 'ZZ whatsapp '.uniqid(), 'type' => 'sales', 'counts_in_reports' => 1, 'rotten_days' => 30, 'is_default' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $stage = fn (string $label, string $code, int $order) => DB::table('lead_pipeline_stages')->insertGetId(['name' => $label, 'code' => $code, 'probability' => 10, 'sort_order' => $order, 'lead_pipeline_id' => $pipelineId]);

    $open = [$stage('Etapa 1', 'zz-1-'.uniqid(), 1), $stage('Etapa 2', 'zz-2-'.uniqid(), 2)];

    Pipeline::forgetCounted();

    return ['pipeline' => $pipelineId, 'open' => $open, 'won' => $stage('Ganho', 'won', 98), 'lost' => $stage('Perdido', 'lost', 99)];
}

function awaLead(array $p, ?string $phone = null): Lead
{
    $personId = DB::table('persons')->insertGetId([
        'name' => 'Maria Teste',
        'emails' => '[]',
        'contact_numbers' => $phone === '' ? null : json_encode([['value' => $phone ?? awaPhone(), 'label' => 'work']]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $id = DB::table('leads')->insertGetId([
        'title' => 'ZZ lead whatsapp '.uniqid(), 'lead_value' => 100, 'status' => 1, 'user_id' => null, 'person_id' => $personId,
        'lead_pipeline_id' => $p['pipeline'], 'lead_pipeline_stage_id' => $p['open'][0],
        'stage_entered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return Lead::query()->withoutGlobalScopes()->findOrFail($id);
}

function awaSession(string $channel = 'cloud', string $status = 'WORKING'): Session
{
    $session = Session::query()->forceCreate([
        'channel' => $channel,
        'name' => 'Numero automacao',
        'external_id' => 'awa-'.uniqid(),
        'status' => $status,
    ]);

    // The approved templates of the number, as the Meta API lists them.
    Cache::forever('whatsapp.cloud.templates.'.$session->id, [
        ['name' => 'awa_oferta', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}, temos novidade.']]],
        ['name' => 'awa_sem_mapa', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}, veja {{2}}.']]],
        ['name' => 'awa_pendente', 'language' => 'pt_BR', 'status' => 'PENDING', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Ainda não aprovado.']]],
    ]);

    TemplateVariableMap::query()->updateOrCreate(
        ['template_name' => 'awa_oferta', 'template_language' => 'pt_BR'],
        ['sources' => ['contact_first_name']],
    );

    return $session;
}

function awaNode(string $id, string $type, array $config): array
{
    return ['id' => $id, 'type' => $type, 'config' => $config, 'position' => ['x' => 0, 'y' => 0]];
}

function awaEdge(string $source, string $target): array
{
    return ['id' => 'e-'.$source.'-'.$target, 'source' => $source, 'target' => $target, 'branch' => null];
}

function awaSend(string $template = 'awa_oferta', ?int $sessionId = null): array
{
    return ['type' => 'send_whatsapp_template', 'template' => $template, 'language' => 'pt_BR', 'session_id' => $sessionId];
}

function awaRule(array $nodes, array $edges, string $status = 'on', bool $once = false): AutomationRule
{
    $data = FlowValidator::validateRule(['name' => 'ZZ whatsapp '.uniqid(), 'status' => $status, 'run_once_per_lead' => $once, 'flow' => ['nodes' => $nodes, 'edges' => $edges]]);

    return AutomationRule::query()->create($data);
}

/** Entrou na etapa 2 → enviar modelo. */
function awaSendRule(array $p, array $send, string $status = 'on'): AutomationRule
{
    return awaRule([
        awaNode('t', 'trigger', ['trigger_type' => 'stage_entered', 'pipeline_id' => $p['pipeline'], 'stage_id' => $p['open'][1], 'from_stage_id' => null]),
        awaNode('a', 'action', $send),
    ], [awaEdge('t', 'a')], $status);
}

/** Entrou na etapa 2 → enviar modelo → Esperar 24 h (cancela se responder) → enviar modelo. */
function awaFollowUpRule(array $p): AutomationRule
{
    return awaRule([
        awaNode('t', 'trigger', ['trigger_type' => 'stage_entered', 'pipeline_id' => $p['pipeline'], 'stage_id' => $p['open'][1], 'from_stage_id' => null]),
        awaNode('a1', 'action', awaSend()),
        awaNode('w', 'wait', ['amount' => 24, 'unit' => 'hours', 'cancel_on_stage_change' => true, 'cancel_on_reply' => true]),
        awaNode('a2', 'action', awaSend()),
    ], [awaEdge('t', 'a1'), awaEdge('a1', 'w'), awaEdge('w', 'a2')]);
}

function awaEnter(Lead $lead, int $stageId): void
{
    $lead->refresh()->update(['lead_pipeline_stage_id' => $stageId, 'stage_entered_at' => now()]);
}

function awaRun(AutomationRule $rule): AutomationRun
{
    return AutomationRun::query()->where('rule_id', $rule->id)->orderByDesc('id')->firstOrFail();
}

function awaMessages(Lead $lead)
{
    return Message::query()->whereIn('conversation_id', Conversation::query()->where('lead_id', $lead->id)->select('id'))->orderBy('id')->get();
}

/** An outgoing message already in a chat with this phone (another source, another lead). */
function awaOutbound(Session $session, string $phone, string $source, string $type = 'template', ?int $leadId = null): Message
{
    $conversation = Conversation::query()->create([
        'session_id' => $session->id, 'chat_id' => '55'.$phone.'@c.us', 'canal_origem' => $session->channel, 'contact_phone' => '55'.$phone,
        'lead_id' => $leadId, 'status' => 'open',
    ]);

    return Message::query()->forceCreate([
        'conversation_id' => $conversation->id, 'direction' => 'outbound', 'status' => 'sent', 'source' => $source,
        'content' => 'Mensagem anterior', 'message_type' => $type,
    ]);
}

function awaUser(array $permissions): User
{
    $roleId = DB::table('roles')->insertGetId([
        'name' => 'ZZ automacoes '.uniqid(), 'description' => 'teste', 'permission_type' => 'custom',
        'permissions' => json_encode($permissions), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $id = DB::table('users')->insertGetId([
        'name' => 'Usuario Automacao', 'email' => 'awa-'.uniqid().'@example.test', 'password' => Hash::make('secret-123'),
        'status' => 1, 'role_id' => $roleId, 'view_permission' => 'global', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return User::query()->findOrFail($id);
}

function awaAdmin(): User
{
    return User::query()->findOrFail(DB::table('users')->where('role_id', DB::table('roles')->where('permission_type', 'all')->value('id'))->min('id'));
}

// ---------------------------------------------------------------- sending

it('queues an approved template to the lead through the official number, as an automation', function () {
    $p = awaPipeline();
    $session = awaSession();
    $rule = awaSendRule($p, awaSend());
    $lead = awaLead($p);

    awaEnter($lead, $p['open'][1]);

    $run = awaRun($rule);
    $message = awaMessages($lead)->sole();
    $conversation = Conversation::query()->findOrFail($message->conversation_id);

    expect($run->status)->toBe('ok')
        ->and(collect($run->steps)->last()['action'])->toBe('send_whatsapp_template')
        ->and(collect($run->steps)->last()['detail'])->toContain('awa_oferta')->toContain('Oi Maria, temos novidade.')
        ->and($message->source)->toBe('automation')
        ->and($message->direction)->toBe('outbound')
        ->and($message->status)->toBe('queued')
        ->and($message->message_type)->toBe('template')
        ->and($message->content)->toBe('Oi Maria, temos novidade.')
        ->and($message->sender_name)->toContain($rule->name)
        ->and($message->template_payload['name'])->toBe('awa_oferta')
        ->and($conversation->lead_id)->toBe($lead->id)
        ->and($conversation->session_id)->toBe($session->id);

    Bus::assertDispatched(SendWhatsAppMessage::class);
});

it('only describes the send in test mode and in a simulation, creating nothing', function () {
    $p = awaPipeline();
    awaSession();
    $rule = awaSendRule($p, awaSend(), 'test');
    $lead = awaLead($p);

    awaEnter($lead, $p['open'][1]);

    $run = awaRun($rule);

    expect($run->status)->toBe('dry_run')
        ->and(collect($run->steps)->last()['status'])->toBe('ok')
        ->and(collect($run->steps)->last()['detail'])->toContain('Enviaria o modelo "awa_oferta"')->toContain('Oi Maria, temos novidade.')
        ->and(Conversation::query()->where('lead_id', $lead->id)->exists())->toBeFalse()
        ->and(awaMessages($lead))->toHaveCount(0);

    $simulated = app(Engine::class)->simulate($rule, $lead->refresh());

    expect($simulated->status)->toBe('dry_run')
        ->and(Conversation::query()->where('lead_id', $lead->id)->exists())->toBeFalse();

    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('skips a phone on the opt-out list', function () {
    $p = awaPipeline();
    awaSession();
    $rule = awaSendRule($p, awaSend());
    $phone = awaPhone();
    $lead = awaLead($p, $phone);

    OptOuts::add($phone, 'manual');

    awaEnter($lead, $p['open'][1]);

    $run = awaRun($rule);

    expect($run->status)->toBe('ok')
        ->and(collect($run->steps)->last()['status'])->toBe('skipped')
        ->and(collect($run->steps)->last()['detail'])->toContain('opt-out')
        ->and(awaMessages($lead))->toHaveCount(0);
});

it('stops at the daily cap of automatic templates per lead, failed sends not counting', function () {
    config(['automations.whatsapp_daily_per_lead' => 1]);

    $p = awaPipeline();
    awaSession();
    $rule = awaSendRule($p, awaSend());
    $lead = awaLead($p);

    awaEnter($lead, $p['open'][1]);
    expect(awaMessages($lead))->toHaveCount(1);

    // Back and in again a bit later: already one in the last 24 hours.
    Carbon::setTestNow(now()->addHour());
    awaEnter($lead, $p['open'][0]);
    awaEnter($lead, $p['open'][1]);

    expect(collect(awaRun($rule)->steps)->last()['status'])->toBe('skipped')
        ->and(collect(awaRun($rule)->steps)->last()['detail'])->toContain('últimas 24 horas')
        ->and(awaMessages($lead))->toHaveCount(1);

    // A failed send does not count; 0 = no cap.
    awaMessages($lead)->sole()->forceFill(['status' => 'failed'])->save();
    Carbon::setTestNow(now()->addHour());
    awaEnter($lead, $p['open'][0]);
    awaEnter($lead, $p['open'][1]);

    expect(awaMessages($lead))->toHaveCount(2);

    config(['automations.whatsapp_daily_per_lead' => 0]);
    Carbon::setTestNow(now()->addHour());
    awaEnter($lead, $p['open'][0]);
    awaEnter($lead, $p['open'][1]);

    expect(awaMessages($lead))->toHaveCount(3);
});

it('fails on a variable with no saved meaning and leaves no empty conversation behind', function () {
    $p = awaPipeline();
    awaSession();
    $rule = awaSendRule($p, awaSend('awa_sem_mapa'));
    $lead = awaLead($p);

    awaEnter($lead, $p['open'][1]);

    $run = awaRun($rule);

    expect($run->status)->toBe('failed')
        ->and($run->error)->toContain('significado')
        ->and(Conversation::query()->where('lead_id', $lead->id)->exists())->toBeFalse()
        ->and(Conversation::query()->where('contact_phone', LeadConversation::phoneOf($lead))->exists())->toBeFalse();

    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('fails without the official number, with it offline, without a phone, with a template not approved or when the Meta fails', function () {
    $p = awaPipeline();

    // The chosen number was removed after the flow was saved.
    $gone = awaSession();
    $rule = awaSendRule($p, awaSend('awa_oferta', $gone->id));
    $gone->delete();
    awaEnter(awaLead($p), $p['open'][1]);

    expect(awaRun($rule)->status)->toBe('failed')->and(awaRun($rule)->error)->toContain('nenhum número oficial');
    $rule->delete();

    $offline = awaSession('cloud', 'STOPPED');
    $rule = awaSendRule($p, awaSend('awa_oferta', $offline->id));
    awaEnter(awaLead($p), $p['open'][1]);

    expect(awaRun($rule)->error)->toContain('desconectado');
    $rule->delete();

    $session = awaSession();
    $rule = awaSendRule($p, awaSend('awa_oferta', $session->id));
    awaEnter(awaLead($p, ''), $p['open'][1]);

    expect(awaRun($rule)->error)->toContain('não tem telefone');
    $rule->delete();

    $rule = awaSendRule($p, awaSend('awa_pendente', $session->id));
    $lead = awaLead($p);
    awaEnter($lead, $p['open'][1]);

    expect(awaRun($rule)->error)->toContain('não está aprovado')
        ->and(Conversation::query()->where('lead_id', $lead->id)->exists())->toBeFalse();
    $rule->delete();

    // A number whose templates cannot be listed (no access token): nothing is created.
    $broken = Session::query()->forceCreate(['channel' => 'cloud', 'name' => 'Numero sem token', 'external_id' => 'awa-'.uniqid(), 'status' => 'WORKING']);
    $rule = awaSendRule($p, awaSend('awa_oferta', $broken->id));
    $lead = awaLead($p);
    awaEnter($lead, $p['open'][1]);

    expect(awaRun($rule)->error)->toContain('a Meta não listou')
        ->and(Conversation::query()->where('lead_id', $lead->id)->exists())->toBeFalse();

    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

// ---------------------------------------------------------------- cancel_on_reply

it('cancels the follow-up when the lead replied on WhatsApp after the flow started', function () {
    $p = awaPipeline();
    awaSession();
    $rule = awaFollowUpRule($p);
    $phone = awaPhone();
    $lead = awaLead($p, $phone);

    awaEnter($lead, $p['open'][1]);

    $wait = AutomationWait::query()->where('rule_id', $rule->id)->sole();

    expect($wait->context['cancel_on_reply'])->toBeTrue()->and(awaMessages($lead))->toHaveCount(1);

    // The lead answers an hour later on another number (WAHA), in a chat nobody linked, phone spelled without the 55.
    $waha = awaSession('waha');
    Conversation::query()->create([
        'session_id' => $waha->id, 'chat_id' => '55'.$phone.'@c.us', 'canal_origem' => 'waha', 'contact_phone' => '55'.$phone,
        'status' => 'open', 'last_inbound_at' => now()->addHour(),
    ]);

    Carbon::setTestNow(now()->addHours(25));
    Artisan::call('automations:tick');

    expect($wait->refresh()->status)->toBe('cancelled')
        ->and($wait->reason)->toContain('respondeu no WhatsApp')
        ->and(awaRun($rule)->status)->toBe('skipped')
        ->and(awaMessages($lead))->toHaveCount(1);
});

it('does not cancel the follow-up for a reply from before the flow started', function () {
    $p = awaPipeline();
    $session = awaSession();
    $rule = awaFollowUpRule($p);
    $phone = awaPhone();
    $lead = awaLead($p, $phone);

    // An old conversation: the lead wrote yesterday.
    Conversation::query()->create([
        'session_id' => $session->id, 'chat_id' => '55'.$phone.'@c.us', 'canal_origem' => 'cloud', 'contact_phone' => '55'.$phone,
        'lead_id' => $lead->id, 'status' => 'open', 'last_inbound_at' => now()->subDay(),
    ]);

    awaEnter($lead, $p['open'][1]);

    Carbon::setTestNow(now()->addHours(25));
    Artisan::call('automations:tick');

    expect(AutomationWait::query()->where('rule_id', $rule->id)->sole()->status)->toBe('resumed')
        ->and(awaRun($rule)->status)->toBe('ok')
        ->and(awaMessages($lead))->toHaveCount(2);
});

it('resumes with no reply and sends the follow-up', function () {
    $p = awaPipeline();
    awaSession();
    $rule = awaFollowUpRule($p);
    $lead = awaLead($p);

    awaEnter($lead, $p['open'][1]);

    Carbon::setTestNow(now()->addHours(25));
    Artisan::call('automations:tick');

    $run = awaRun($rule);

    expect($run->status)->toBe('ok')
        ->and(collect($run->steps)->pluck('action')->all())->toBe(['trigger', 'send_whatsapp_template', 'wait', 'wait_resumed', 'send_whatsapp_template'])
        ->and(awaMessages($lead))->toHaveCount(2)
        ->and(awaMessages($lead)->pluck('conversation_id')->unique())->toHaveCount(1);
});

// ---------------------------------------------------------------- validation

it('validates the action without calling the Meta', function () {
    $p = awaPipeline();
    $cloud = awaSession();
    $waha = awaSession('waha');
    $trigger = awaNode('t', 'trigger', ['trigger_type' => 'stage_entered', 'pipeline_id' => $p['pipeline'], 'stage_id' => $p['open'][1], 'from_stage_id' => null]);

    $flow = fn (array $send) => ['nodes' => [$trigger, awaNode('a', 'action', $send)], 'edges' => [awaEdge('t', 'a')]];

    $noTemplate = FlowValidator::sanitize($flow(['type' => 'send_whatsapp_template', 'template' => '', 'language' => '']));
    $notCloud = FlowValidator::sanitize($flow(awaSend('awa_oferta', $waha->id)));
    $ok = FlowValidator::sanitize($flow(awaSend('awa_oferta', $cloud->id) + ['extra' => 'x']));

    expect($noTemplate['errors']['a'])->toContain('Escolha um modelo aprovado do WhatsApp.')
        ->and($notCloud['errors']['a'])->toContain('Escolha um número oficial (API da Meta) existente.')
        ->and($ok['errors'])->toBe([])
        ->and($ok['flow']['nodes'][1]['config'])->toBe(['type' => 'send_whatsapp_template', 'template' => 'awa_oferta', 'language' => 'pt_BR', 'session_id' => $cloud->id]);

    expect(fn () => awaRule($flow(['type' => 'send_whatsapp_template', 'template' => '', 'language' => '']), [awaEdge('t', 'a')]))->toThrow(ValidationException::class);

    // The old format (API clients) too.
    $errors = [];
    RuleValidator::action(['type' => 'send_whatsapp_template', 'template' => 'x'], 'actions.0', $errors, null);

    expect($errors)->toHaveKey('actions.0.language');

    Http::assertNothingSent();
});

it('stores cancel_on_reply only when it is on, so the hash of saved flows does not change', function () {
    $wait = fn (array $config) => FlowValidator::sanitize(['nodes' => [awaNode('w', 'wait', $config)], 'edges' => []])['flow']['nodes'][0]['config'];
    $old = ['amount' => 2, 'unit' => 'hours', 'cancel_on_stage_change' => true];

    expect($wait($old))->toBe($old)
        ->and($wait($old + ['cancel_on_reply' => false]))->toBe($old)
        ->and($wait($old + ['cancel_on_reply' => true]))->toBe($old + ['cancel_on_reply' => true]);

    $flow = ['nodes' => [awaNode('w', 'wait', $old)], 'edges' => []];
    $saved = FlowValidator::sanitize($flow)['flow'];
    $again = FlowValidator::sanitize(['nodes' => [awaNode('w', 'wait', $old + ['cancel_on_reply' => false])], 'edges' => []])['flow'];

    expect(FlowGraph::hash($again))->toBe(FlowGraph::hash($saved));
});

// ---------------------------------------------------------------- recipe and screen

it('ships the WhatsApp follow-up recipe in test mode, with the templates to choose', function () {
    $recipe = collect(Recipes::all(collect()))->firstWhere('key', 'whatsapp_follow_up');
    $result = FlowValidator::sanitize($recipe['rule']['flow']);
    $nodes = collect($result['flow']['nodes']);

    expect($recipe['rule']['status'])->toBe('test')
        ->and($nodes->pluck('type')->all())->toBe(['trigger', 'action', 'wait', 'action', 'wait', 'action'])
        ->and($nodes->where('type', 'wait')->pluck('config.amount')->all())->toBe([24, 48])
        ->and($nodes->where('type', 'wait')->every(fn ($node) => $node['config']['cancel_on_reply'] === true && $node['config']['cancel_on_stage_change'] === true))->toBeTrue()
        ->and($nodes->where('type', 'action')->pluck('config.type')->unique()->all())->toBe(['send_whatsapp_template'])
        ->and($result['general'])->toBe([])
        // Only the choices left to the person: the stage and the three templates.
        ->and(array_keys($result['errors']))->toBe(['trigger', 'action-1', 'action-2', 'action-3']);
});

it('opens the screen without asking the Meta, and lists numbers and templates on their own route', function () {
    $session = awaSession();
    // No access token: listing its templates fails like a Meta error would.
    $broken = Session::query()->forceCreate(['channel' => 'cloud', 'name' => 'Numero sem lista', 'external_id' => 'awa-'.uniqid(), 'status' => 'WORKING']);
    Cache::forget('whatsapp.cloud.templates.'.$broken->id);

    $this->actingAs(awaAdmin(), 'user')
        ->get(route('admin.automations.index'))
        ->assertOk()
        ->assertViewHas('options', fn ($options) => ! array_key_exists('whatsapp_numbers', $options) && $options['whatsapp_daily_per_lead'] === 2)
        ->assertViewHas('urls', fn ($urls) => $urls['whatsapp_templates'] === route('admin.automations.whatsapp_templates'))
        ->assertSee('whatsapp_follow_up', false);

    Http::assertNothingSent();

    $numbers = collect($this->getJson(route('admin.automations.whatsapp_templates'))->assertOk()->json('data'))->keyBy('id');

    expect($numbers[$session->id]['error'])->toBeNull()
        ->and(collect($numbers[$session->id]['templates'])->pluck('mapped', 'name')->all())->toBe(['awa_oferta' => true, 'awa_sem_mapa' => false])
        ->and($numbers[$broken->id]['templates'])->toBe([])
        ->and($numbers[$broken->id]['error'])->not->toBeEmpty();

    // Same permissions as creating or editing an automation.
    $this->actingAs(awaUser(['settings.automation.automations']), 'user')
        ->getJson(route('admin.automations.whatsapp_templates'))->assertForbidden();

    $this->actingAs(awaUser(['settings.automation.automations', 'settings.automation.automations.edit']), 'user')
        ->getJson(route('admin.automations.whatsapp_templates'))->assertOk();
});

// ---------------------------------------------------------------- review fixes

it('does not count its own template as contact, so "sem atividade" does not send forever', function () {
    config(['automations.whatsapp_daily_per_lead' => 0]);

    $p = awaPipeline();
    $session = awaSession();
    $rule = awaRule([
        awaNode('t', 'trigger', ['trigger_type' => 'no_activity', 'pipeline_id' => $p['pipeline'], 'stage_id' => null, 'amount' => 24, 'unit' => 'hours']),
        awaNode('a', 'action', awaSend()),
    ], [awaEdge('t', 'a')]);
    $lead = awaLead($p);
    DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays(2)]);
    $runs = fn () => AutomationRun::query()->where('rule_id', $rule->id)->where('lead_id', $lead->id)->count();

    Artisan::call('automations:tick');

    expect($runs())->toBe(1)->and(awaMessages($lead))->toHaveCount(1);

    // Two days later: the template it sent is not a new contact, so the same silence never fires again.
    Carbon::setTestNow(now()->addDays(2));
    Artisan::call('automations:tick');
    Artisan::call('automations:tick');

    expect($runs())->toBe(1)->and(awaMessages($lead))->toHaveCount(1);

    // A message sent by a person is contact: a new silence, and 24 h later a new send.
    Message::query()->forceCreate([
        'conversation_id' => awaMessages($lead)->first()->conversation_id, 'direction' => 'outbound', 'status' => 'sent',
        'source' => 'crm', 'content' => 'Oi, tudo bem?', 'message_type' => 'text',
    ]);

    Carbon::setTestNow(now()->addHours(25));
    Artisan::call('automations:tick');

    expect($runs())->toBe(2)->and(awaMessages($lead)->where('source', 'automation'))->toHaveCount(2);
});

it('checks the opt-out of the phone the template really goes to, in a live run and in test mode', function () {
    $p = awaPipeline();
    $session = awaSession();
    $lead = awaLead($p);
    $other = awaPhone();

    // An existing chat linked to the lead, with another phone, which asked to leave.
    Conversation::query()->create([
        'session_id' => $session->id, 'chat_id' => '55'.$other.'@c.us', 'canal_origem' => 'cloud', 'contact_phone' => '55'.$other,
        'lead_id' => $lead->id, 'status' => 'open',
    ]);
    OptOuts::add($other, 'manual');

    $test = awaSendRule($p, awaSend(), 'test');
    $live = awaSendRule($p, awaSend());
    awaEnter($lead, $p['open'][1]);

    foreach ([$test, $live] as $rule) {
        expect(collect(awaRun($rule)->steps)->last()['status'])->toBe('skipped')
            ->and(collect(awaRun($rule)->steps)->last()['detail'])->toContain('opt-out');
    }

    expect(awaMessages($lead))->toHaveCount(0);
    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('takes the exit text from someone who only got automation templates, and from nobody else', function () {
    $p = awaPipeline();
    awaSession();
    awaSendRule($p, awaSend());
    $phone = awaPhone();
    $lead = awaLead($p, $phone);

    awaEnter($lead, $p['open'][1]);

    $conversation = Conversation::query()->findOrFail(awaMessages($lead)->sole()->conversation_id);

    CampaignInbound::handle($conversation, new Message(['direction' => 'inbound', 'content' => '  nao QUERO receber ']));

    expect(OptOuts::has($phone))->toBeTrue();

    // The same text from a phone no automatic send ever reached: just a message.
    $stranger = awaPhone();
    $waha = awaSession('waha');
    $chat = Conversation::query()->create([
        'session_id' => $waha->id, 'chat_id' => '55'.$stranger.'@c.us', 'canal_origem' => 'waha', 'contact_phone' => '55'.$stranger, 'status' => 'open',
    ]);
    Message::query()->forceCreate(['conversation_id' => $chat->id, 'direction' => 'outbound', 'status' => 'sent', 'source' => 'crm', 'content' => 'Oi', 'message_type' => 'text']);

    CampaignInbound::handle($chat, new Message(['direction' => 'inbound', 'content' => 'Não quero receber']));

    expect(OptOuts::has($stranger))->toBeFalse();
});

it('counts every automatic template sent to the phone in the cap, from duplicated leads and other sources too', function () {
    config(['automations.whatsapp_daily_per_lead' => 1]);

    $p = awaPipeline();
    $session = awaSession();
    $rule = awaSendRule($p, awaSend());
    $phone = awaPhone();
    $first = awaLead($p, $phone);
    $twin = awaLead($p, $phone);

    awaEnter($first, $p['open'][1]);
    awaEnter($twin, $p['open'][1]);

    expect(awaMessages($first))->toHaveCount(1)
        ->and(awaMessages($twin))->toHaveCount(0)
        ->and(collect(awaRun($rule)->steps)->last()['detail'])->toContain('modelos automáticos');

    // A campaign template to the phone counts; a reminder of the team ("crm") and a text from the API do not.
    $phone2 = awaPhone();
    $lead = awaLead($p, $phone2);
    awaOutbound($session, $phone2, 'crm');
    awaOutbound(awaSession('waha'), $phone2, 'api', 'text');
    awaEnter($lead, $p['open'][1]);

    expect(awaMessages($lead)->where('source', 'automation'))->toHaveCount(1);

    $phone3 = awaPhone();
    $lead = awaLead($p, $phone3);
    awaOutbound(awaSession('waha'), $phone3, 'campaign');
    awaEnter($lead, $p['open'][1]);

    expect(awaMessages($lead))->toHaveCount(0)
        ->and(collect(awaRun($rule)->steps)->last()['status'])->toBe('skipped');
});

it('waits for the lock of the phone, and gives up only when it is still held after 10 seconds', function () {
    $p = awaPipeline();
    awaSession();
    // Two rules on the same event: the second one waits its turn and sends too (the cap allows 2).
    $first = awaSendRule($p, awaSend());
    $second = awaSendRule($p, awaSend());
    $phone = awaPhone();
    $lead = awaLead($p, $phone);

    awaEnter($lead, $p['open'][1]);

    expect(awaMessages($lead))->toHaveCount(2)
        ->and(collect(awaRun($second)->steps)->last()['status'])->toBe('ok');

    // A lock that is never released (another worker stuck on the same phone): skipped after 10 s,
    // nothing sent. The waiting is faked and moves the frozen clock.
    Sleep::fake(syncWithCarbon: true);
    $first->delete();
    config(['automations.whatsapp_daily_per_lead' => 0]);
    $lock = Cache::lock('automations.whatsapp.'.CampaignPhone::canonical($phone), 60);
    expect($lock->get())->toBeTrue();

    awaEnter($lead, $p['open'][0]);
    awaEnter($lead, $p['open'][1]);

    expect(collect(awaRun($second)->steps)->last()['status'])->toBe('skipped')
        ->and(collect(awaRun($second)->steps)->last()['detail'])->toContain('em andamento')
        ->and(awaMessages($lead))->toHaveCount(2);

    $lock->release();
});

it('counts replies from the first template the run sent, not from the start of the run', function () {
    $p = awaPipeline();
    awaSession();
    // Entrou → Esperar 1 h (sem cancelar) → modelo → Esperar 24 h (cancela se responder) → modelo.
    $rule = awaRule([
        awaNode('t', 'trigger', ['trigger_type' => 'stage_entered', 'pipeline_id' => $p['pipeline'], 'stage_id' => $p['open'][1], 'from_stage_id' => null]),
        awaNode('w1', 'wait', ['amount' => 1, 'unit' => 'hours', 'cancel_on_stage_change' => true]),
        awaNode('a1', 'action', awaSend()),
        awaNode('w2', 'wait', ['amount' => 24, 'unit' => 'hours', 'cancel_on_stage_change' => true, 'cancel_on_reply' => true]),
        awaNode('a2', 'action', awaSend()),
    ], [awaEdge('t', 'w1'), awaEdge('w1', 'a1'), awaEdge('a1', 'w2'), awaEdge('w2', 'a2')]);
    $phone = awaPhone();
    $lead = awaLead($p, $phone);

    awaEnter($lead, $p['open'][1]);

    // The lead writes 30 minutes in, before any template of this run.
    $waha = awaSession('waha');
    $chat = Conversation::query()->create([
        'session_id' => $waha->id, 'chat_id' => '55'.$phone.'@c.us', 'canal_origem' => 'waha', 'contact_phone' => '55'.$phone,
        'status' => 'open', 'last_inbound_at' => now()->addMinutes(30),
    ]);

    Carbon::setTestNow(now()->addMinutes(61));
    Artisan::call('automations:tick');

    expect(awaMessages($lead))->toHaveCount(1)
        ->and(collect(awaRun($rule)->steps)->firstWhere('action', 'send_whatsapp_template')['sent_at'])->toBe(now()->toDateTimeString());

    Carbon::setTestNow(now()->addHours(25));
    Artisan::call('automations:tick');

    expect(awaRun($rule)->status)->toBe('ok')->and(awaMessages($lead))->toHaveCount(2);

    // A reply after the first template cancels (a new run of the same flow).
    awaEnter($lead, $p['open'][0]);
    awaEnter($lead, $p['open'][1]);
    Carbon::setTestNow(now()->addMinutes(61));
    Artisan::call('automations:tick');
    $chat->update(['last_inbound_at' => now()->addMinute()]);
    Carbon::setTestNow(now()->addHours(25));
    Artisan::call('automations:tick');

    expect(awaRun($rule)->status)->toBe('skipped')->and(awaMessages($lead))->toHaveCount(3);
});
