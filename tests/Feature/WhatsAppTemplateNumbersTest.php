<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Webkul\WhatsApp\Models\ReminderSetting;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Models\TemplateVariableMap;

uses(DatabaseTransactions::class);

/** Templates per official number: pick first, copy to another account. All data and every Meta call are fake. */
beforeEach(function () {
    Session::query()->where('channel', 'cloud')->delete();
    ReminderSetting::query()->delete();

    $this->from = tnNumber('ZZ Antigo', '991', '881');
    $this->to = tnNumber('ZZ Novo', '992', '882');
    $this->actingAs(getDefaultAdmin(), 'user');
});

function tnNumber(string $name, string $phoneId, string $waba): Session
{
    return Session::query()->create(['channel' => 'cloud', 'name' => $name, 'external_id' => $phoneId, 'status' => 'WORKING', 'credentials' => ['access_token' => 'test-token-zz', 'waba_id' => $waba]]);
}

function tnTemplate(string $name, array $components = [['type' => 'BODY', 'text' => 'Olá {{1}}', 'example' => ['body_text' => [['Maria']]]]]): array
{
    return ['id' => 'id-'.$name, 'name' => $name, 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $components];
}

function tnGraph(array $from, array $to = []): void
{
    Http::fake([
        'graph.facebook.com/*/881/message_templates*' => Http::response(['data' => $from]),
        'graph.facebook.com/*/882/message_templates*' => fn (Request $request) => $request->method() === 'POST'
            ? Http::response(['id' => '1', 'status' => 'PENDING'])
            : Http::response(['data' => $to]),
    ]);
}

it('asks for the number first when there is more than one', function () {
    tnGraph([tnTemplate('a')]);

    $this->getJson(route('admin.whatsapp.templates.list'))->assertOk()->assertJsonPath('session_id', null)->assertJsonPath('data', [])->assertJsonCount(2, 'numbers');

    Http::assertNothingSent();

    $this->getJson(route('admin.whatsapp.templates.list', ['session_id' => $this->from->id]))->assertOk()->assertJsonPath('session_id', $this->from->id)->assertJsonCount(1, 'data');
});

it('copies an approved template to the other account with its components', function () {
    $template = tnTemplate('confirmacao_zz');
    tnGraph([$template]);

    $this->postJson(route('admin.whatsapp.templates.copy'), ['from_session_id' => $this->from->id, 'session_id' => $this->to->id, 'name' => 'confirmacao_zz', 'language' => 'pt_BR'])
        ->assertCreated()->assertJsonPath('data.status', 'PENDING');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/882/')
        && $request['name'] === 'confirmacao_zz' && $request['components'] === $template['components']);
});

it('does not copy media templates, nor between numbers of the same account', function () {
    tnGraph([tnTemplate('foto_zz', [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Oi']])]);
    $data = ['from_session_id' => $this->from->id, 'session_id' => $this->to->id, 'name' => 'foto_zz', 'language' => 'pt_BR'];

    $this->postJson(route('admin.whatsapp.templates.copy'), $data)->assertStatus(422)->assertJsonPath('message', trans('whatsapp::app.templates.copy_unsupported'));

    $this->to->update(['credentials' => ['access_token' => 'test-token-zz', 'waba_id' => '881']]);

    $this->postJson(route('admin.whatsapp.templates.copy'), $data)->assertStatus(422)->assertJsonPath('message', trans('whatsapp::app.templates.copy_same_account'));

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
});

it('keeps the meaning of the variables while another account still has the template', function () {
    TemplateVariableMap::query()->create(['template_name' => 'zz_map', 'template_language' => 'pt_BR', 'sources' => ['contact_first_name']]);
    Http::fake([
        'graph.facebook.com/*/881/message_templates*' => Http::response(['data' => [tnTemplate('zz_map')]]),
        'graph.facebook.com/*/882/message_templates*' => Http::response(['success' => true]),
    ]);

    $this->deleteJson(route('admin.whatsapp.templates.destroy'), ['session_id' => $this->to->id, 'id' => '1', 'name' => 'zz_map', 'language' => 'pt_BR'])->assertOk();

    expect(TemplateVariableMap::sourcesFor('zz_map', 'pt_BR'))->toBe(['contact_first_name']);
});

it('lets the reminders pick which number sends them', function () {
    tnGraph([tnTemplate('do_antigo')], [tnTemplate('do_novo')]);

    $this->getJson(route('admin.whatsapp.reminders.show'))->assertOk()->assertJsonPath('data.session_id', $this->from->id)->assertJsonCount(2, 'numbers');
    $this->getJson(route('admin.whatsapp.reminders.templates', ['session_id' => $this->to->id]))->assertOk()->assertJsonPath('data.0.name', 'do_novo');

    $this->putJson(route('admin.whatsapp.reminders.update'), ['enabled' => false, 'activity_type' => 'meeting', 'session_id' => $this->to->id])->assertOk();

    expect(ReminderSetting::query()->first()->session_id)->toBe($this->to->id);
});
