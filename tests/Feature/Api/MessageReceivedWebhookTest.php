<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Webkul\WhatsApp\Api\Models\ApiWebhook;
use Webkul\WhatsApp\Api\Support\WebhookEvents;
use Webkul\WhatsApp\Channels\Events\InboundMessage;
use Webkul\WhatsApp\Channels\Waha\WahaEventHandler;
use Webkul\WhatsApp\Models\Session;

uses(DatabaseTransactions::class);

/**
 * Outgoing webhook "message.received": one delivery per new message from a contact in a
 * one-to-one chat, on both channels. Needs a migrated and seeded database.
 */
function inbound(Session $session, array $overrides = []): InboundMessage
{
    $args = array_merge([
        'session' => $session->external_id,
        'chatId' => '5561999990000@c.us',
        'phone' => '5561999990000',
        'lid' => null,
        'contactName' => 'Cliente Teste',
        'externalId' => 'wamid.'.uniqid(),
        'fromMe' => false,
        'source' => 'phone',
        'type' => 'text',
        'body' => 'Oi, aceitam Unimed?',
        'mediaPath' => null,
        'mediaMime' => null,
        'mediaFilename' => null,
        'sentAt' => new DateTimeImmutable,
        'channel' => $session->channel,
    ], $overrides);

    return new InboundMessage(...$args);
}

function messageSession(string $channel = 'waha'): Session
{
    return Session::query()->forceCreate([
        'channel' => $channel,
        'name' => 'Teste '.$channel,
        'external_id' => 'ext-'.$channel.'-'.uniqid(),
        'status' => 'WORKING',
    ]);
}

beforeEach(function () {
    WebhookEvents::reset();
    Http::fake();

    ApiWebhook::create([
        'name' => 'teste', 'url' => 'http://127.0.0.1:9/hook', 'secret' => 'whsec_test',
        'events' => ['message.received'], 'is_active' => true,
    ]);
});

it('delivers a signed message.received for a new inbound message', function () {
    $session = messageSession();

    app(WahaEventHandler::class)->handle(inbound($session));
    WebhookEvents::flush();

    Http::assertSent(function (Request $request) {
        $body = json_decode($request->body(), true);
        $timestamp = $request->header('X-CRM-Timestamp')[0] ?? '';

        return $request->header('X-CRM-Event')[0] === 'message.received'
            && $body['event'] === 'message.received'
            && $body['data']['message']['direction'] === 'inbound'
            && $body['data']['message']['content'] === 'Oi, aceitam Unimed?'
            && $body['data']['conversation']['channel'] === 'waha'
            && $body['data']['conversation']['contact_phone'] === '5561999990000'
            && $request->header('X-CRM-Signature')[0] === 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->body(), 'whsec_test');
    });
});

it('does not repeat the event for a message the CRM already stored', function () {
    $session = messageSession();
    $event = inbound($session);

    app(WahaEventHandler::class)->handle($event);
    WebhookEvents::flush();
    WebhookEvents::reset();

    app(WahaEventHandler::class)->handle($event);
    WebhookEvents::flush();

    Http::assertSentCount(1);
});

it('does not fire for messages sent by the team or in groups', function () {
    $session = messageSession();

    app(WahaEventHandler::class)->handle(inbound($session, ['fromMe' => true, 'source' => 'phone']));
    app(WahaEventHandler::class)->handle(inbound($session, ['chatId' => '120363000000000000@g.us', 'phone' => null]));
    WebhookEvents::flush();

    Http::assertNothingSent();
});

it('only reaches webhooks subscribed to the event', function () {
    ApiWebhook::query()->update(['events' => ['lead.created']]);
    WebhookEvents::reset();

    app(WahaEventHandler::class)->handle(inbound(messageSession()));
    WebhookEvents::flush();

    Http::assertNothingSent();
});

it('accepts message.received as a registrable event', function () {
    expect(WebhookEvents::EVENTS)->toContain('message.received');
});
