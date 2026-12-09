<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Webkul\WhatsApp\Api\Models\ApiKey;
use Webkul\WhatsApp\Jobs\SendWhatsAppMessage;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Models\Session;

uses(DatabaseTransactions::class);

/**
 * First contact by template to a lead that has no conversation yet (POST /leads/{id}/send-template).
 * Needs a migrated and seeded database. Every test names its own session, so a real number in
 * the database never gets picked.
 */
beforeEach(function () {
    test()->withoutMiddleware(ThrottleRequests::class);
    Bus::fake();
});

function firstContactHeaders(): array
{
    [, $token] = ApiKey::issue('first-contact-test', ['read', 'write'], null);

    return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
}

function firstContactSession(string $channel = 'cloud', string $status = 'WORKING'): Session
{
    $session = Session::query()->forceCreate([
        'channel' => $channel,
        'name' => 'Teste primeiro contato '.$channel,
        'external_id' => 'ext-fc-'.$channel.'-'.uniqid(),
        'status' => $status,
    ]);

    // The approved templates of the number, as the Meta API lists them.
    Cache::put('whatsapp.cloud.templates.'.$session->id, [[
        'name' => 'gestantes_primeiro_contato',
        'language' => 'pt_BR',
        'status' => 'APPROVED',
        'category' => 'MARKETING',
        'components' => [['type' => 'BODY', 'text' => 'Oi, {{1}}! Aqui é da Clínica Assertiva.']],
    ]], 300);

    return $session;
}

function firstContactLead(?string $phone = '+55 61 90000-7701'): int
{
    $person = ['name' => 'Maria Teste Primeiro Contato'];

    if ($phone !== null) {
        $person['phone'] = $phone;
    }

    return test()->postJson('/api/v1/leads', ['title' => 'Lead primeiro contato', 'person' => $person], firstContactHeaders())
        ->assertCreated()
        ->json('data.id');
}

function firstContactBody(Session $session, array $extra = []): array
{
    return array_merge([
        'name' => 'gestantes_primeiro_contato',
        'language' => 'pt_BR',
        'variables' => ['Maria'],
        'session_id' => $session->id,
    ], $extra);
}

it('opens the conversation and queues the template for a lead that never wrote', function () {
    $session = firstContactSession();
    $leadId = firstContactLead();

    $response = test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session), firstContactHeaders())
        ->assertCreated()
        ->assertJsonPath('data.type', 'template')
        ->assertJsonPath('data.content', 'Oi, Maria! Aqui é da Clínica Assertiva.');

    $conversation = Conversation::query()->findOrFail($response->json('data.conversation_id'));

    expect($conversation->lead_id)->toBe($leadId)
        ->and($conversation->session_id)->toBe($session->id)
        ->and($conversation->contact_phone)->toBe('5561900007701')
        ->and(Message::query()->where('conversation_id', $conversation->id)->where('message_type', 'template')->count())->toBe(1);

    Bus::assertDispatched(SendWhatsAppMessage::class);
});

it('reuses the chat with the lead phone that nobody linked yet', function () {
    $session = firstContactSession();
    $leadId = firstContactLead();
    $chat = Conversation::query()->forceCreate([
        'canal_origem' => 'cloud',
        'session_id' => $session->id,
        'chat_id' => '5561900007701@c.us',
        'contact_phone' => '5561900007701',
        'status' => 'open',
    ]);

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session), firstContactHeaders())
        ->assertCreated()
        ->assertJsonPath('data.conversation_id', $chat->id);

    expect($chat->fresh()->lead_id)->toBe($leadId)
        ->and(Conversation::query()->where('session_id', $session->id)->count())->toBe(1);
});

it('skips the lead that already wrote when only_if_no_inbound is set', function () {
    $session = firstContactSession();
    $leadId = firstContactLead();
    Conversation::query()->forceCreate([
        'canal_origem' => 'cloud',
        'session_id' => $session->id,
        'chat_id' => '5561900007701@c.us',
        'contact_phone' => '5561900007701',
        'lead_id' => $leadId,
        'status' => 'open',
        'last_inbound_at' => now()->subMinutes(5),
    ]);

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session, ['only_if_no_inbound' => true]), firstContactHeaders())
        ->assertStatus(409)
        ->assertJsonPath('error', 'already_replied');

    expect(Message::query()->where('message_type', 'template')->count())->toBe(0);
    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('leaves no empty conversation behind when the template is refused', function () {
    $session = firstContactSession();
    $leadId = firstContactLead();

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session, ['name' => 'nao_existe']), firstContactHeaders())
        ->assertStatus(422)
        ->assertJsonPath('error', 'template_unavailable');

    expect(Conversation::query()->where('session_id', $session->id)->count())->toBe(0);
    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('leaves no empty conversation behind when the variables are wrong', function () {
    $session = firstContactSession();
    $leadId = firstContactLead();

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session, ['variables' => []]), firstContactHeaders())
        ->assertStatus(422);

    expect(Conversation::query()->where('session_id', $session->id)->count())->toBe(0);
    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('keeps a conversation that already existed when the send is refused', function () {
    $session = firstContactSession();
    $leadId = firstContactLead();
    $chat = Conversation::query()->forceCreate([
        'canal_origem' => 'cloud',
        'session_id' => $session->id,
        'chat_id' => '5561900007701@c.us',
        'contact_phone' => '5561900007701',
        'lead_id' => $leadId,
        'status' => 'open',
    ]);

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session, ['name' => 'nao_existe']), firstContactHeaders())
        ->assertStatus(422);

    expect(Conversation::query()->whereKey($chat->id)->exists())->toBeTrue();
});

it('applies the follow-up limits when asked', function () {
    config(['whatsapp.api_followup.cloud' => ['max' => 2, 'gap_hours' => 24]]);
    $session = firstContactSession();
    $leadId = firstContactLead();

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session, ['followup' => true]), firstContactHeaders())
        ->assertCreated()
        ->assertJsonPath('data.followup', true);

    // A second one right away is inside the 24 h gap.
    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session, ['followup' => true]), firstContactHeaders())
        ->assertStatus(409)
        ->assertJsonPath('error', 'followup_gap');
});

it('refuses a lead without phone', function () {
    $session = firstContactSession();
    $leadId = firstContactLead(null);

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody($session), firstContactHeaders())
        ->assertStatus(422)
        ->assertJsonPath('error', 'no_phone');
});

it('refuses an offline number and never uses an unofficial one', function () {
    $leadId = firstContactLead();

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody(firstContactSession('cloud', 'STOPPED')), firstContactHeaders())
        ->assertStatus(409)
        ->assertJsonPath('error', 'session_offline');

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody(firstContactSession('waha')), firstContactHeaders())
        ->assertStatus(404)
        ->assertJsonPath('error', 'no_number');

    Bus::assertNotDispatched(SendWhatsAppMessage::class);
});

it('needs a key with write permission', function () {
    $leadId = firstContactLead();
    [, $token] = ApiKey::issue('read-only', ['read'], null);

    test()->postJson("/api/v1/leads/{$leadId}/send-template", firstContactBody(firstContactSession()), ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
        ->assertForbidden();
});
