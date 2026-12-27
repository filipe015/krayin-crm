<?php

namespace Webkul\WhatsApp\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Webkul\WhatsApp\Models\AiAgent;
use Webkul\WhatsApp\Models\AiAgentRun;
use Webkul\WhatsApp\Models\AiAgentSource;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Support\AiAgentClient;
use Webkul\WhatsApp\Support\AiAgentException;
use Webkul\WhatsApp\Support\WahaSessions;

/**
 * Agente de IA: one agent per WhatsApp number. The API key goes in and never comes back out; the
 * "Testar" tab asks the provider but sends nothing on WhatsApp.
 */
class AiAgentController extends Controller
{
    private const MAX_SOURCES = 200;

    private const SOURCE_LIMIT = 10000;

    /** Earlier turns of the test conversation sent with a message. */
    private const HISTORY_LIMIT = 20;

    private const MODEL_RULE = 'regex:/^[A-Za-z0-9._:\/\-]{1,100}$/';

    private const KEY_RULE = 'regex:/^[\x21-\x7E]{20,300}$/';

    public function index(Request $request): View
    {
        $sessions = $this->sessions()->orderBy('name')->get(['id', 'name', 'channel']);

        $session = $request->filled('session')
            ? $sessions->firstWhere('id', (int) $request->query('session')) ?? abort(404)
            : ($sessions->count() === 1 ? $sessions->first() : null);

        return view('whatsapp::ai-agent.index', [
            'sessions' => $sessions->map(fn (Session $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'channel' => $item->channel,
            ])->values()->all(),
            'state' => $session ? $this->state($this->agent($session)) : null,
            'urls' => $session ? $this->urls($session) : ['page' => route('admin.ai-agent.index')],
            'sessionId' => $session?->id ?? 0,
            'canEdit' => bouncer()->hasPermission('ai-agent.edit'),
            'recommended' => AiAgentClient::RECOMMENDED_MODELS,
        ]);
    }

    /**
     * Personality, playbook and mode. "automatico" answers real customers, so it needs the
     * connection and the personality, and a queue to wait and answer outside the webhook.
     */
    public function updateSettings(Request $request, int $number): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['sometimes', 'required', Rule::in(AiAgent::MODES)],
            'name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'tone' => ['sometimes', 'required', Rule::in(AiAgent::TONES)],
            'sells' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'goal' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'never_do' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'disclose_ai' => ['sometimes', 'required', 'boolean'],
            'playbook' => ['sometimes', 'required', Rule::in(AiAgent::PLAYBOOKS)],
            'playbook_steps' => ['sometimes', 'nullable', 'array', 'max:12'],
            'playbook_steps.*.title' => ['required', 'string', 'max:80'],
            'playbook_steps.*.text' => ['required', 'string', 'max:500'],
            'only_numbers' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'max_replies' => ['sometimes', 'required', 'integer', 'min:1', 'max:50'],
        ]);

        $agent = $this->agent($this->session($number));
        $turningOn = ($data['mode'] ?? null) === 'automatico' && $agent->mode !== 'automatico';
        $agent->fill($data);

        if ($turningOn) {
            abort_unless($agent->hasConnection() && filled($agent->sells) && filled($agent->goal), 422, trans('whatsapp::app.ai_agent.overview.not_ready'));
            abort_if(config('queue.default') === 'sync', 422, trans('whatsapp::app.ai_agent.overview.needs_queue'));

            $agent->activated_at = now();
        }

        $agent->save();

        return response()->json($this->state($agent));
    }

    /**
     * Provider, key and model. An empty key keeps the saved one, but only for the same provider:
     * a key is never sent to a provider other than the one it was given for.
     */
    public function updateConnection(Request $request, int $number): JsonResponse
    {
        $data = $this->connectionInput($request);
        $agent = $this->agent($this->session($number));

        $data['api_key'] = $this->resolveKey($agent, $data);

        $agent->fill($data)->save();

        return response()->json($this->state($agent));
    }

    public function testConnection(Request $request, int $number): JsonResponse
    {
        $data = $this->connectionInput($request);
        $agent = $this->agent($this->session($number));

        try {
            AiAgentClient::ping($data['provider'], $this->resolveKey($agent, $data), $data['model']);
        } catch (AiAgentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => trans('whatsapp::app.ai_agent.connection.works')]);
    }

    /**
     * The models to choose from, read from the provider with the typed key or the saved one.
     */
    public function models(Request $request, int $number): JsonResponse
    {
        $data = $this->connectionInput($request, 'nullable');
        $agent = $this->agent($this->session($number));

        try {
            $models = AiAgentClient::models($data['provider'], $this->resolveKey($agent, $data));
        } catch (AiAgentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['models' => $models]);
    }

    public function storeSource(Request $request, int $number): JsonResponse
    {
        $data = $request->validate($this->sourceRules());
        $agent = $this->agent($this->session($number));

        abort_if($agent->exists && $agent->sources()->count() >= self::MAX_SOURCES, 422, trans('whatsapp::app.ai_agent.knowledge.too_many'));

        $agent->save();
        $agent->sources()->create($data);

        return response()->json($this->state($agent), 201);
    }

    public function updateSource(Request $request, int $number, int $sourceId): JsonResponse
    {
        $agent = $this->agent($this->session($number));
        $item = $this->source($agent, $sourceId);

        $item->fill($request->validate(array_map(fn (array $rules) => ['sometimes', ...$rules], $this->sourceRules())))->save();

        return response()->json($this->state($agent));
    }

    public function destroySource(int $number, int $sourceId): JsonResponse
    {
        $agent = $this->agent($this->session($number));

        $this->source($agent, $sourceId)->delete();

        return response()->json($this->state($agent));
    }

    /**
     * The "Testar" tab: asks the provider with the saved configuration and records the decision.
     * Nothing is sent on WhatsApp.
     */
    public function test(Request $request, int $number): JsonResponse
    {
        // The earlier turns come from the screen: the test conversation is not kept as one.
        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'history' => ['sometimes', 'array', 'max:'.self::HISTORY_LIMIT],
            'history.*.role' => ['required', Rule::in(['cliente', 'agente'])],
            'history.*.text' => ['required', 'string', 'max:2000'],
            'ddd' => ['sometimes', 'nullable', 'digits:2'],
        ]);
        $agent = $this->agent($this->session($number));

        abort_unless($agent->exists && $agent->hasConnection(), 422, trans('whatsapp::app.ai_agent.test.not_connected'));

        $run = $agent->runs()->create(['question' => $data['message']] + AiAgentClient::decide($agent, $data['message'], $data['history'] ?? [], $data['ddd'] ?? null));

        return response()->json(['run' => $this->presentRun($run), 'state' => $this->state($agent)]);
    }

    public function runs(int $number): JsonResponse
    {
        $agent = $this->agent($this->session($number));

        if (! $agent->exists) {
            return response()->json(['data' => [], 'current_page' => 1, 'last_page' => 1, 'total' => 0]);
        }

        $page = $agent->runs()->orderByDesc('id')->paginate(15);

        return response()->json([
            'data' => array_map(fn (AiAgentRun $run) => $this->presentRun($run), $page->items()),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    /**
     * The numbers the logged user may see: the ones of this installation and, for a user
     * restricted by number, only theirs.
     */
    private function sessions(): Builder
    {
        $query = WahaSessions::scope(Session::query());
        $allowed = bouncer()->getAllowedSessionIds();

        return $allowed === null ? $query : $query->whereIn('id', $allowed);
    }

    private function session(int $id): Session
    {
        return $this->sessions()->findOrFail($id);
    }

    /**
     * The agent of the number, or an unsaved one with the defaults until something is saved.
     */
    private function agent(Session $session): AiAgent
    {
        return AiAgent::query()->where('whatsapp_session_id', $session->id)->first()
            ?? (new AiAgent)->forceFill(['whatsapp_session_id' => $session->id]);
    }

    /**
     * Only a source of this agent; any other id is "not found".
     */
    private function source(AiAgent $agent, int $id): AiAgentSource
    {
        abort_unless($agent->exists, 404);

        return $agent->sources()->whereKey($id)->firstOrFail();
    }

    private function sourceRules(): array
    {
        return [
            'type' => ['required', Rule::in(AiAgentSource::TYPES)],
            'title' => ['required', 'string', 'max:150'],
            'content' => ['required', 'string', 'max:'.self::SOURCE_LIMIT],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @return array{provider: string, model?: ?string, api_key: ?string}
     */
    private function connectionInput(Request $request, string $model = 'required'): array
    {
        $request->merge(['api_key' => trim((string) $request->input('api_key')), 'model' => trim((string) $request->input('model'))]);

        return $request->validate([
            'provider' => ['required', Rule::in(AiAgent::PROVIDERS)],
            'model' => [$model, 'string', self::MODEL_RULE],
            'api_key' => ['nullable', 'string', self::KEY_RULE],
        ]) + ['api_key' => null];
    }

    private function resolveKey(AiAgent $agent, array $data): string
    {
        if (filled($data['api_key'])) {
            return $data['api_key'];
        }

        if (! filled($agent->api_key)) {
            throw ValidationException::withMessages(['api_key' => trans('whatsapp::app.ai_agent.connection.key_required')]);
        }

        if ($agent->provider !== $data['provider']) {
            throw ValidationException::withMessages(['api_key' => trans('whatsapp::app.ai_agent.connection.key_for_provider')]);
        }

        return $agent->api_key;
    }

    /**
     * Everything the screen shows about an agent. Never the key: only whether there is one.
     */
    private function state(AiAgent $agent): array
    {
        $sources = $agent->exists ? $agent->sources()->orderBy('id')->get() : collect();
        [$fitted, $left] = $agent->exists ? AiAgentClient::knowledge($agent) : [[], 0];
        $tested = $agent->exists && $agent->runs()->whereNull('error')->exists();
        $active = $sources->where('is_active', true)->count();

        return [
            'agent' => [
                'name' => $agent->name,
                'mode' => $agent->mode,
                'provider' => $agent->provider,
                'model' => $agent->model,
                'has_api_key' => filled($agent->api_key),
                'tone' => $agent->tone,
                'sells' => $agent->sells,
                'goal' => $agent->goal,
                'never_do' => $agent->never_do,
                'disclose_ai' => $agent->disclose_ai,
                'playbook' => $agent->playbook,
                'only_numbers' => $agent->only_numbers,
                'max_replies' => (int) $agent->max_replies,
                'playbook_steps' => array_values((array) $agent->playbook_steps),
            ],
            'sources' => $sources->map(fn (AiAgentSource $source) => [
                'id' => $source->id,
                'type' => $source->type,
                'title' => $source->title,
                'content' => $source->content,
                'is_active' => $source->is_active,
            ])->values()->all(),
            'knowledge' => [
                'used' => array_sum(array_map(fn (array $source) => mb_strlen($source['title']) + mb_strlen($source['content']), $fitted)),
                'limit' => AiAgentClient::KNOWLEDGE_LIMIT,
                'left' => $left,
            ],
            'checklist' => [
                'connection' => $agent->hasConnection(),
                'personality' => filled($agent->sells) && filled($agent->goal),
                'knowledge' => $active,
                'test' => $tested,
            ],
        ];
    }

    private function presentRun(AiAgentRun $run): array
    {
        return [
            'id' => $run->id,
            'at' => $run->created_at?->timezone(config('app.timezone'))->format('d/m/Y H:i'),
            'question' => $run->question,
            'answer' => $run->answer,
            'action' => $run->action,
            'reason' => $run->reason,
            'sources_used' => array_values(array_map(fn ($source) => (string) ($source['title'] ?? ''), (array) $run->sources_used)),
            'input_tokens' => $run->input_tokens,
            'output_tokens' => $run->output_tokens,
            'error' => $run->error,
        ];
    }

    private function urls(Session $session): array
    {
        $id = ['number' => $session->id];

        return [
            'page' => route('admin.ai-agent.index'),
            'settings' => route('admin.ai-agent.settings.update', $id),
            'connection' => route('admin.ai-agent.connection.update', $id),
            'ping' => route('admin.ai-agent.connection.test', $id),
            'models' => route('admin.ai-agent.connection.models', $id),
            'sources' => route('admin.ai-agent.sources.store', $id),
            'source' => route('admin.ai-agent.sources.update', $id + ['sourceId' => '__ID__']),
            'test' => route('admin.ai-agent.test', $id),
            'runs' => route('admin.ai-agent.runs', $id),
        ];
    }
}
