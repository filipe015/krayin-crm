<?php

use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Response;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Webkul\Automations\Models\AutomationRule;
use Webkul\Automations\Models\AutomationRun;
use Webkul\Automations\Support\AutomationContext;
use Webkul\Automations\Support\Engine;
use Webkul\Automations\Support\FlowGraph;
use Webkul\Automations\Support\FlowValidator;
use Webkul\Automations\Support\Placeholders;
use Webkul\Automations\Support\Recipes;
use Webkul\Automations\Support\RuleValidator;
use Webkul\Automations\Support\TriggerMatcher;
use Webkul\Lead\Models\Lead;
use Webkul\Lead\Models\Pipeline;
use Webkul\WhatsApp\Channels\Events\InboundMessage;
use Webkul\WhatsApp\Channels\Waha\WahaEventHandler;
use Webkul\WhatsApp\Jobs\SendAgentNotification;
use Webkul\WhatsApp\Jobs\SendWhatsAppMessage;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\LeadSetting;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Models\TemplateVariableMap;
use Webkul\WhatsApp\Support\Campaigns\CampaignSchema;
use Webkul\WhatsApp\Support\LeadCreationSettings;

uses(DatabaseTransactions::class);

/**
 * Gatilho "Mensagem do lead no WhatsApp" (lead_message). The messages go through the real webhook
 * handler (WAHA and Cloud); the automation runs only once the deferred callbacks run (after the
 * response). All data here is fictitious.
 */
const ALM_HMAC = 'zz-lead-message-hmac-secret-0123456789';

beforeEach(function () {
    config([
        'automations.enabled' => true, 'automations.max_depth' => 3, 'automations.max_nodes' => 30,
        'automations.whatsapp_daily_per_lead' => 2,
        'whatsapp.notify.session' => 'alm-notices', 'whatsapp.notify.to' => '11999990000', 'whatsapp.notify.events' => '',
        'whatsapp.waha.hmac_secret' => ALM_HMAC, 'whatsapp.waha.sessions' => '',
        'whatsapp.auto_lead.mode' => 'off',
        'cache.default' => 'array',
    ]);
    app()->setLocale('pt_BR');
    AutomationContext::reset();
    Http::preventStrayRequests();
    Http::fake();
    Bus::fake([SendAgentNotification::class, SendWhatsAppMessage::class]);
    CampaignSchema::flush();
    LeadSetting::query()->delete();
    LeadCreationSettings::forget();
    Carbon::setTestNow(Carbon::parse('2026-11-20 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function almPhone(): string
{
    return '11'.'9'.random_int(6, 9).str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT);
}

function almPipeline(): array
{
    $pipelineId = DB::table('lead_pipelines')->insertGetId(['name' => 'ZZ mensagem '.uniqid(), 'type' => 'sales', 'counts_in_reports' => 1, 'rotten_days' => 30, 'is_default' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $stage = fn (string $label, string $code, int $order) => DB::table('lead_pipeline_stages')->insertGetId(['name' => $label, 'code' => $code, 'probability' => 10, 'sort_order' => $order, 'lead_pipeline_id' => $pipelineId]);

    $open = [$stage('Etapa 1', 'zz-1-'.uniqid(), 1), $stage('Etapa 2', 'zz-2-'.uniqid(), 2)];
    $stage('Ganho', 'won', 98);
    $stage('Perdido', 'lost', 99);

    Pipeline::forgetCounted();

    return ['pipeline' => $pipelineId, 'open' => $open];
}

function almLead(array $p, string $phone): Lead
{
    $personId = DB::table('persons')->insertGetId([
        'name' => 'Maria Teste', 'emails' => '[]', 'contact_numbers' => json_encode([['value' => $phone, 'label' => 'work']]),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $id = DB::table('leads')->insertGetId([
        'title' => 'ZZ lead mensagem '.uniqid(), 'lead_value' => 100, 'status' => 1, 'user_id' => null, 'person_id' => $personId,
        'lead_pipeline_id' => $p['pipeline'], 'lead_pipeline_stage_id' => $p['open'][0],
        'stage_entered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return Lead::query()->withoutGlobalScopes()->findOrFail($id);
}

function almSession(string $channel = 'waha'): Session
{
    return Session::query()->forceCreate(['channel' => $channel, 'name' => 'Numero '.$channel, 'external_id' => 'alm-'.$channel.'-'.uniqid(), 'status' => 'WORKING']);
}

/** A one-to-one chat of the session already linked to the lead. */
function almChat(Session $session, Lead $lead, string $phone): Conversation
{
    return Conversation::query()->create([
        'session_id' => $session->id, 'chat_id' => '55'.$phone.'@c.us', 'canal_origem' => $session->channel,
        'contact_phone' => '55'.$phone, 'lead_id' => $lead->id, 'status' => 'open',
    ]);
}

function almInbound(Session $session, string $phone, array $overrides = []): InboundMessage
{
    return new InboundMessage(...array_merge([
        'session' => $session->external_id, 'chatId' => '55'.$phone.'@c.us', 'phone' => '55'.$phone, 'lid' => null,
        'contactName' => 'Maria Teste', 'externalId' => 'wamid.'.uniqid('', true), 'fromMe' => false, 'source' => 'app',
        'type' => 'text', 'body' => 'Oi', 'mediaPath' => null, 'mediaMime' => null, 'mediaFilename' => null,
        'sentAt' => new DateTimeImmutable, 'channel' => $session->channel,
    ], $overrides));
}

/** The webhook got the message; then the response went out (deferred callbacks). */
function almReceive(Session $session, string $phone, array $overrides = []): void
{
    app(WahaEventHandler::class)->handle(almInbound($session, $phone, $overrides));
    app(DeferredCallbackCollection::class)->invoke();
}

function almNode(string $id, string $type, array $config): array
{
    return ['id' => $id, 'type' => $type, 'config' => $config, 'position' => ['x' => 0, 'y' => 0]];
}

function almEdge(string $source, string $target): array
{
    return ['id' => 'e-'.$source.'-'.$target, 'source' => $source, 'target' => $target, 'branch' => null];
}

function almNotify(string $message = '{{nome}} mandou: “{{mensagem}}”. Abrir: {{link}}'): array
{
    return ['type' => 'notify_whatsapp', 'to' => '11988887777', 'message' => $message];
}

/** Mensagem do lead → (ações). */
function almRule(array $actions, string $keywords = 'agendar, marcar, horário', int $window = 60, string $status = 'on', bool $once = false): AutomationRule
{
    $nodes = [almNode('t', 'trigger', ['trigger_type' => 'lead_message', 'keywords' => $keywords, 'window_minutes' => $window])];
    $edges = [];
    $previous = 't';

    foreach (array_values($actions) as $index => $action) {
        $nodes[] = almNode('a'.$index, 'action', $action);
        $edges[] = almEdge($previous, 'a'.$index);
        $previous = 'a'.$index;
    }

    $data = FlowValidator::validateRule(['name' => 'ZZ mensagem '.uniqid(), 'status' => $status, 'run_once_per_lead' => $once, 'flow' => ['nodes' => $nodes, 'edges' => $edges]]);

    return AutomationRule::query()->create($data);
}

function almRuns(AutomationRule $rule)
{
    return AutomationRun::query()->where('rule_id', $rule->id)->orderBy('id')->get();
}

/** Runs that really went (or would go, in test mode) through the actions. */
function almClaimed(AutomationRule $rule)
{
    return almRuns($rule)->filter(fn (AutomationRun $run) => $run->status !== AutomationRun::STATUS_SKIPPED)->values();
}

function almNotices(): array
{
    return Bus::dispatched(SendAgentNotification::class)->map(fn ($job) => $job->text)->values()->all();
}

/** A WAHA envelope of a text message, as the webhook receives it. */
function almEnvelope(string $session, string $phone, string $text): array
{
    $id = strtoupper(uniqid('ZZ'));

    return [
        'event' => 'message',
        'session' => $session,
        'payload' => [
            'id' => 'false_55'.$phone.'@c.us_'.$id, 'timestamp' => time(), 'from' => '55'.$phone.'@c.us', 'fromMe' => false,
            'source' => 'app', 'body' => $text, 'hasMedia' => false,
            '_data' => ['Info' => ['Chat' => '55'.$phone.'@s.whatsapp.net', 'IsGroup' => false, 'ID' => $id, 'PushName' => 'Maria Teste', 'MediaType' => '']],
        ],
    ];
}

// ---------------------------------------------------------------- matching

it('matches any of the words, ignoring case and accents; an empty list matches anything', function () {
    expect(TriggerMatcher::containsAny('agendar, marcar, horário', 'Quero MARCAR uma consulta'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('agendar, marcar, horário', 'Tem horario amanhã?'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('agendar, marcar, horario', 'Qual o HORÁRIO de vocês?'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('agendar, marcar, horário', 'Quanto custa?'))->toBeFalse()
        ->and(TriggerMatcher::containsAny('fim de semana', 'abre no fim   de semana?'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('agendar', ''))->toBeFalse()
        ->and(TriggerMatcher::containsAny('', ''))->toBeTrue()
        ->and(TriggerMatcher::containsAny(' , ,', 'qualquer coisa'))->toBeTrue();
});

it('matches from the start of a word, so "marcar" is not found inside "desmarcar"', function () {
    expect(TriggerMatcher::containsAny('marcar', 'Preciso desmarcar a consulta'))->toBeFalse()
        ->and(TriggerMatcher::containsAny('marcar', 'Posso remarcar?'))->toBeFalse()
        ->and(TriggerMatcher::containsAny('marcar', 'Quero marcar.'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('marcar', '(marcar) amanhã'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('horário', 'Quais os horários?'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('fim de semana', 'Atende no fim de semana?'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('fim de semana', 'Atende no fim de semanas?'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('de semana', 'fim desemana'))->toBeFalse();
});

it('never matches everything because of a word with nothing left to compare (emoji, non-Latin script)', function () {
    expect(TriggerMatcher::containsAny('🙂', 'qualquer coisa'))->toBeFalse()
        ->and(TriggerMatcher::containsAny('こんにちは, 🙂', 'qualquer coisa'))->toBeFalse()
        ->and(TriggerMatcher::containsAny('🙂, agendar', 'quero agendar'))->toBeTrue()
        ->and(TriggerMatcher::containsAny('🙂, agendar', 'oi'))->toBeFalse();

    $errors = [];
    RuleValidator::trigger('lead_message', ['keywords' => 'agendar, 🙂🙂', 'window_minutes' => 60], $errors);
    expect($errors)->toHaveKey('trigger_config.keywords')
        ->and($errors['trigger_config.keywords'])->toBe(trans('automations::app.validation.keywords_letters'));

    $errors = [];
    RuleValidator::trigger('lead_message', ['keywords' => 'こんにちは', 'window_minutes' => 60], $errors);
    expect($errors)->toHaveKey('trigger_config.keywords');

    $errors = [];
    RuleValidator::trigger('lead_message', ['keywords' => 'agendar 🙂, horário', 'window_minutes' => 60], $errors);
    expect($errors)->toBe([]);
});

// ---------------------------------------------------------------- receiving

it('notifies the team after the response, with an excerpt of the message, on WAHA and on the official number', function (string $channel) {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession($channel);
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $rule = almRule([almNotify()]);

    app(WahaEventHandler::class)->handle(almInbound($session, $phone, ['body' => "Oi!\nQuero agendar   uma avaliação"]));

    // Still inside the webhook request: nothing ran yet.
    expect(almRuns($rule))->toHaveCount(0)
        ->and(Message::query()->where('direction', 'inbound')->whereIn('conversation_id', Conversation::query()->where('lead_id', $lead->id)->select('id'))->count())->toBe(1);

    app(DeferredCallbackCollection::class)->invoke();

    $run = almRuns($rule)->sole();

    expect($run->status)->toBe('ok')
        ->and($run->trigger)->toBe('lead_message')
        ->and(almNotices())->toBe(['Maria Teste mandou: “Oi! Quero agendar uma avaliação”. Abrir: '.Placeholders::link($lead)]);
})->with(['waha', 'cloud']);

it('fires through the signed WAHA webhook only after the response went out', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $rule = almRule([almNotify()]);

    $body = json_encode(almEnvelope($session->external_id, $phone, 'Posso marcar para sexta?'));

    $this->call('POST', route('admin.whatsapp.waha.webhook'), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_WEBHOOK_HMAC' => hash_hmac('sha512', $body, ALM_HMAC),
    ], $body)->assertOk()->assertJson(['received' => true]);

    expect(almRuns($rule)->sole()->status)->toBe('ok')
        ->and(almNotices()[0])->toContain('“Posso marcar para sexta?”');
});

it('also fires for the first message, the one that just created the lead', function () {
    $p = almPipeline();
    config(['whatsapp.auto_lead.mode' => 'all', 'whatsapp.auto_lead.pipeline_id' => $p['pipeline'], 'whatsapp.auto_lead.stage_id' => $p['open'][0]]);

    $phone = almPhone();
    $session = almSession('waha');
    $rule = almRule([almNotify()]);

    almReceive($session, $phone, ['body' => 'Olá, queria agendar']);

    $conversation = Conversation::query()->where('session_id', $session->id)->sole();

    expect($conversation->lead_id)->not->toBeNull()
        ->and(almRuns($rule)->sole()->lead_id)->toBe($conversation->lead_id)
        ->and(almNotices())->toHaveCount(1);
});

it('never fires for our own messages, groups, unsupported types, chats without a lead or a message without the words', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $rule = almRule([almNotify()]);

    almReceive($session, $phone, ['body' => 'Vou agendar para você', 'fromMe' => true]);
    almReceive($session, $phone, ['body' => 'Alguém quer agendar?', 'chatId' => '120363000000000001@g.us', 'phone' => null]);
    almReceive($session, $phone, ['body' => null, 'unsupported' => 'poll']);
    almReceive($session, almPhone(), ['body' => 'quero agendar']);
    almReceive($session, $phone, ['body' => 'Quanto custa?']);
    almReceive($session, $phone, ['body' => null, 'type' => 'audio', 'mediaPath' => '/files/a.ogg', 'mediaMime' => 'audio/ogg']);

    expect(almRuns($rule))->toHaveCount(0)->and(almNotices())->toBe([]);

    // The same message delivered twice by the webhook: one run.
    $event = almInbound($session, $phone, ['body' => 'quero agendar']);
    app(WahaEventHandler::class)->handle($event);
    app(WahaEventHandler::class)->handle($event);
    app(DeferredCallbackCollection::class)->invoke();

    expect(almClaimed($rule))->toHaveCount(1);
});

it('matches the caption of a photo, and an audio only with an empty list, shown as a label', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $words = almRule([almNotify('foto: {{mensagem}}')]);
    $any = almRule([almNotify('qualquer: {{mensagem}}')], '');

    almReceive($session, $phone, ['type' => 'image', 'body' => 'Dá para marcar com esse modelo?', 'mediaPath' => '/files/a.jpg', 'mediaMime' => 'image/jpeg']);

    Carbon::setTestNow(now()->addHours(2));
    almReceive($session, $phone, ['type' => 'audio', 'body' => null, 'mediaPath' => '/files/a.ogg', 'mediaMime' => 'audio/ogg']);

    expect(almClaimed($words))->toHaveCount(1)
        ->and(almClaimed($any))->toHaveCount(2)
        ->and(almNotices())->toContain('foto: [imagem] Dá para marcar com esse modelo?')
        ->and(almNotices())->toContain('qualquer: [áudio]');
});

it('does nothing with the module off, and announces nothing when no module listens', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $rule = almRule([almNotify()]);

    config(['automations.enabled' => false]);
    almReceive($session, $phone, ['body' => 'quero agendar']);

    expect(almRuns($rule))->toHaveCount(0);

    // Without the Automations module (nobody listens): not even a deferred callback.
    config(['automations.enabled' => true]);
    Event::forget('whatsapp.lead.message.received');

    app(WahaEventHandler::class)->handle(almInbound($session, $phone, ['body' => 'quero agendar']));

    expect(app(DeferredCallbackCollection::class)->count())->toBe(0)
        ->and(almRuns($rule))->toHaveCount(0);
});

it('still fires when the webhook response is an error (another message of the payload failed)', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('cloud');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $rule = almRule([almNotify()]);

    app(WahaEventHandler::class)->handle(almInbound($session, $phone, ['body' => 'quero agendar']));

    // What the framework does after a 500: only callbacks marked always() run.
    (new InvokeDeferredCallbacks)->terminate(request(), new Response('', 500));

    expect(almRuns($rule)->sole()->status)->toBe('ok')
        ->and(almNotices())->toHaveCount(1);
});

it('never breaks the webhook when the automations fail', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);

    Event::listen('whatsapp.lead.message.received', fn () => throw new RuntimeException('boom'));

    almReceive($session, $phone, ['body' => 'quero agendar']);

    expect(Message::query()->whereIn('conversation_id', Conversation::query()->where('lead_id', $lead->id)->select('id'))->count())->toBe(1);
});

// ---------------------------------------------------------------- window

it('gives one run for a burst of messages; a message without the words does not use the window', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $rule = almRule([almNotify()]);

    // Does not match: the window stays free.
    almReceive($session, $phone, ['body' => 'Boa tarde']);

    almReceive($session, $phone, ['body' => 'Queria agendar']);
    Carbon::setTestNow(now()->addSeconds(20));
    almReceive($session, $phone, ['body' => 'Tem horário amanhã?']);
    Carbon::setTestNow(now()->addSeconds(20));
    almReceive($session, $phone, ['body' => 'Pode ser para marcar às 15h']);

    $runs = almRuns($rule);

    expect(almClaimed($rule))->toHaveCount(1)
        ->and(almNotices())->toHaveCount(1)
        ->and(almNotices()[0])->toContain('“Queria agendar”')
        ->and($runs->where('status', 'skipped'))->toHaveCount(2)
        ->and($runs->last()->error)->toContain('últimos 60 minutos');

    // Another lead is not held by this one.
    $otherPhone = almPhone();
    almChat($session, almLead($p, $otherPhone), $otherPhone);
    almReceive($session, $otherPhone, ['body' => 'quero agendar']);

    expect(almClaimed($rule))->toHaveCount(2);

    // After the window, the same lead fires again.
    Carbon::setTestNow(now()->addMinutes(61));
    almReceive($session, $phone, ['body' => 'Ainda quero agendar']);

    expect(almClaimed($rule))->toHaveCount(3)->and(almNotices())->toHaveCount(3);
});

it('has a window of at least 1 minute, and keeps "only once per lead" when ticked', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $short = almRule([almNotify('curta')], 'agendar', 1);
    $once = almRule([almNotify('uma vez')], 'agendar', 1, 'on', true);

    almReceive($session, $phone, ['body' => 'agendar 1']);
    almReceive($session, $phone, ['body' => 'agendar 2']);
    Carbon::setTestNow(now()->addMinutes(2));
    almReceive($session, $phone, ['body' => 'agendar 3']);

    expect(almClaimed($short))->toHaveCount(2)
        ->and(almClaimed($once))->toHaveCount(1);

    // A window of 0 saved before (or through the API) still holds for at least a minute.
    $short->forceFill(['trigger_config' => ['keywords' => 'agendar', 'window_minutes' => 0]])->save();
    expect(TriggerMatcher::windowMinutes($short->refresh()))->toBe(1);
});

it('checks the window under a lock on the rule, so runs of the same burst never overlap', function () {
    $p = almPipeline();
    $phone = almPhone();
    $lead = almLead($p, $phone);
    $rule = almRule([almNotify()]);
    $engine = app(Engine::class);

    // Two jobs of the same burst (two messages), as two workers would run them.
    DB::enableQueryLog();
    $engine->runFromEvent($rule->id, $lead->id, 'lead_message', ['message_id' => 1, 'text' => 'agendar', 'excerpt' => 'agendar']);
    $engine->runFromEvent($rule->id, $lead->id, 'lead_message', ['message_id' => 2, 'text' => 'marcar', 'excerpt' => 'marcar']);

    $locks = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'automation_rules') && str_contains($query['query'], 'for update'));

    expect($locks)->toHaveCount(2)
        ->and(almClaimed($rule))->toHaveCount(1);
});

it('lets the window and the daily cap hold an automatic reply from the other side', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('cloud');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);

    Cache::forever('whatsapp.cloud.templates.'.$session->id, [
        ['name' => 'alm_resposta', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}, já te respondemos.']]],
    ]);
    TemplateVariableMap::query()->updateOrCreate(['template_name' => 'alm_resposta', 'template_language' => 'pt_BR'], ['sources' => ['contact_first_name']]);

    // Any message → template to the lead (the riskiest setup).
    $rule = almRule([['type' => 'send_whatsapp_template', 'template' => 'alm_resposta', 'language' => 'pt_BR', 'session_id' => $session->id]], '');
    $sent = fn () => Message::query()->whereIn('conversation_id', Conversation::query()->where('lead_id', $lead->id)->select('id'))->where('direction', 'outbound')->count();

    almReceive($session, $phone, ['body' => 'Oi']);
    expect($sent())->toBe(1);

    // The other side answers by itself right away: held by the window.
    Carbon::setTestNow(now()->addMinute());
    almReceive($session, $phone, ['body' => 'Mensagem automática: retornaremos em breve.']);
    expect($sent())->toBe(1);

    // Later on: again, and then the daily cap holds it.
    Carbon::setTestNow(now()->addMinutes(61));
    almReceive($session, $phone, ['body' => 'Mensagem automática: retornaremos em breve.']);
    Carbon::setTestNow(now()->addMinutes(61));
    almReceive($session, $phone, ['body' => 'Mensagem automática: retornaremos em breve.']);

    expect($sent())->toBe(2)
        ->and(collect(almClaimed($rule)->last()->steps)->last()['status'])->toBe('skipped');

    // Our own templates never fired the rule: every run came from a received message.
    expect(almRuns($rule))->toHaveCount(4);
});

// ---------------------------------------------------------------- {{mensagem}}

it('never expands placeholders written by the lead and keeps HTML out of a task title', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $rule = almRule([
        ['type' => 'create_task', 'title' => 'Ligar: {{mensagem}}', 'due_in_days' => 0, 'assignee' => 'owner', 'user_id' => null],
        almNotify('Lead disse: {{mensagem}}'),
    ]);

    almReceive($session, $phone, ['body' => 'agendar {{link}} <img src=x onerror=alert(1)> {{responsavel}}']);

    $title = DB::table('activities')->whereIn('id', DB::table('lead_activities')->where('lead_id', $lead->id)->select('activity_id'))->value('title');

    expect(almNotices()[0])->toBe('Lead disse: agendar {{link}} <img src=x onerror=alert(1)> {{responsavel}}')
        ->and($title)->toBe('Ligar: agendar {{link}} ‹img src=x onerror=alert(1)› {{responsavel}}')
        ->and($title)->not->toContain('<');
});

it('cuts a long message to one short line', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    almRule([almNotify('{{mensagem}}')]);

    almReceive($session, $phone, ['body' => "Quero agendar\n\n".str_repeat('muito texto ', 60)]);

    $text = almNotices()[0];

    expect($text)->not->toContain("\n")
        ->and(mb_strlen($text))->toBeLessThanOrEqual(125)
        ->and($text)->toEndWith('…');
});

it('leaves {{mensagem}} empty after a wait', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);

    $data = FlowValidator::validateRule(['name' => 'ZZ espera', 'status' => 'on', 'run_once_per_lead' => false, 'flow' => [
        'nodes' => [
            almNode('t', 'trigger', ['trigger_type' => 'lead_message', 'keywords' => 'agendar', 'window_minutes' => 60]),
            almNode('w', 'wait', ['amount' => 10, 'unit' => 'minutes', 'cancel_on_stage_change' => true]),
            almNode('a', 'action', almNotify('Depois: [{{mensagem}}]')),
        ],
        'edges' => [almEdge('t', 'w'), almEdge('w', 'a')],
    ]]);
    AutomationRule::query()->create($data);

    almReceive($session, $phone, ['body' => 'quero agendar']);

    Carbon::setTestNow(now()->addMinutes(11));
    Artisan::call('automations:tick');

    expect(almNotices())->toBe(['Depois: []']);
});

// ---------------------------------------------------------------- test mode and simulation

it('only records what it would do in test mode, once per window, and simulates on a lead', function () {
    $p = almPipeline();
    $phone = almPhone();
    $session = almSession('waha');
    $lead = almLead($p, $phone);
    almChat($session, $lead, $phone);
    $rule = almRule([almNotify()], 'agendar, marcar, horário', 60, 'test');

    almReceive($session, $phone, ['body' => 'quero agendar']);
    almReceive($session, $phone, ['body' => 'pode marcar?']);

    $run = almClaimed($rule)->sole();

    expect($run->status)->toBe('dry_run')
        ->and(collect($run->steps)->last()['detail'])->toContain('Avisaria')->toContain('“quero agendar”')
        ->and(almNotices())->toBe([]);

    // Turned on: the test runs do not hold back the live one.
    $rule->forceFill(['status' => 'on'])->save();
    almReceive($session, $phone, ['body' => 'agendar então']);

    expect(almNotices())->toHaveCount(1);

    $simulated = app(Engine::class)->simulate($rule->refresh(), $lead->refresh());

    expect($simulated->status)->toBe('dry_run')
        ->and(collect($simulated->steps)->last()['detail'])->toContain('[mensagem do lead]')
        ->and(almNotices())->toHaveCount(1);
});

// ---------------------------------------------------------------- saving, recipe, old flows

it('validates and cleans the trigger config', function () {
    $errors = [];
    $config = RuleValidator::trigger('lead_message', ['keywords' => ' agendar ,, Marcar,  horário  de  pico ,agendar', 'window_minutes' => '30', 'extra' => 'x'], $errors);

    expect($errors)->toBe([])
        ->and($config)->toBe(['keywords' => 'agendar, Marcar, horário de pico', 'window_minutes' => 30]);

    foreach ([0, -1, 1441, 'abc', 1.5] as $bad) {
        $errors = [];
        RuleValidator::trigger('lead_message', ['keywords' => '', 'window_minutes' => $bad], $errors);
        expect($errors)->toHaveKey('trigger_config.window_minutes');
    }

    $errors = [];
    RuleValidator::trigger('lead_message', ['keywords' => implode(',', range(1, 31))], $errors);
    expect($errors)->toHaveKey('trigger_config.keywords');

    $errors = [];
    expect(RuleValidator::trigger('lead_message', [], $errors))->toBe(['keywords' => '', 'window_minutes' => 60])->and($errors)->toBe([]);
});

it('ships the recipe "Avisar quando o lead quiser agendar" in test mode', function () {
    $recipe = collect(Recipes::all(collect()))->firstWhere('key', 'lead_wants_schedule')['rule'];
    $trigger = FlowGraph::trigger($recipe['flow']);
    $action = collect($recipe['flow']['nodes'])->firstWhere('type', 'action')['config'];

    expect($recipe['status'])->toBe('test')
        ->and($recipe['run_once_per_lead'])->toBeFalse()
        ->and($recipe['trigger_type'])->toBe('lead_message')
        ->and($trigger['config'])->toBe(['trigger_type' => 'lead_message', 'keywords' => 'agendar, marcar, horário', 'window_minutes' => 60])
        ->and($action)->toBe(['type' => 'notify_whatsapp', 'to' => '', 'message' => '{{nome}} mandou: “{{mensagem}}”. Abrir: {{link}}'])
        ->and(trans('automations::app.recipes.lead_wants_schedule.name'))->toBe('Avisar quando o lead quiser agendar')
        ->and(trans('automations::app.triggers.lead_message'))->toBe('Mensagem do lead no WhatsApp');

    // Saved as it comes plus a destination, it is a valid flow.
    $recipe['flow']['nodes'] = collect($recipe['flow']['nodes'])->map(function ($node) {
        if ($node['type'] === 'action') {
            $node['config']['to'] = '11988887777';
        }

        return $node;
    })->all();

    $saved = FlowValidator::validateRule(['name' => $recipe['name'], 'status' => 'test', 'run_once_per_lead' => false, 'flow' => $recipe['flow']]);

    expect($saved['trigger_type'])->toBe('lead_message')
        ->and($saved['trigger_config'])->toBe(['keywords' => 'agendar, marcar, horário', 'window_minutes' => 60]);
});

it('leaves the flows of the other triggers untouched (same config, same hash)', function () {
    $p = almPipeline();
    $flow = ['nodes' => [
        almNode('t', 'trigger', ['trigger_type' => 'stage_entered', 'pipeline_id' => $p['pipeline'], 'stage_id' => $p['open'][1], 'from_stage_id' => null]),
        almNode('a', 'action', almNotify('{{lead}} entrou')),
    ], 'edges' => [almEdge('t', 'a')]];

    $saved = FlowValidator::sanitize($flow)['flow'];
    $again = FlowValidator::sanitize($saved, $saved)['flow'];

    expect(FlowGraph::trigger($saved)['config'])->toBe(['trigger_type' => 'stage_entered', 'pipeline_id' => $p['pipeline'], 'stage_id' => $p['open'][1], 'from_stage_id' => null])
        ->and(FlowGraph::hash($again))->toBe(FlowGraph::hash($saved));
});
