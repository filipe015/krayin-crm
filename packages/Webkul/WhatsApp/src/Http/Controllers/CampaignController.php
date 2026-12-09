<?php

namespace Webkul\WhatsApp\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Webkul\WhatsApp\Channels\Cloud\CloudApiException;
use Webkul\WhatsApp\Models\Campaign;
use Webkul\WhatsApp\Models\CampaignRecipient;
use Webkul\WhatsApp\Models\CampaignSend;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Models\TemplateVariableMap;
use Webkul\WhatsApp\Support\Campaigns\Audience;
use Webkul\WhatsApp\Support\Campaigns\CampaignRunner;
use Webkul\WhatsApp\Support\Campaigns\CampaignSchema;
use Webkul\WhatsApp\Support\TemplateVariables;

/**
 * WhatsApp → Campanhas: list, draft editor (audience, sequence, pace), start / pause / resume /
 * cancel and the detail with counters per person.
 */
class CampaignController extends Controller
{
    /**
     * @var array<int, int> session id => campaign sends in the last 24 h (one query per number)
     */
    private array $sentToday = [];

    public function index(): View
    {
        if (! CampaignSchema::ready()) {
            return $this->missing();
        }

        return view('whatsapp::campaigns.index', [
            'urls' => [
                'list' => route('admin.whatsapp.campaigns.list'),
                'create' => route('admin.whatsapp.campaigns.create'),
                'show' => route('admin.whatsapp.campaigns.show', ['id' => '__ID__']),
                'edit' => route('admin.whatsapp.campaigns.edit', ['id' => '__ID__']),
                'pause' => route('admin.whatsapp.campaigns.pause', ['id' => '__ID__']),
                'resume' => route('admin.whatsapp.campaigns.resume', ['id' => '__ID__']),
                'cancel' => route('admin.whatsapp.campaigns.cancel', ['id' => '__ID__']),
                'optouts' => route('admin.whatsapp.campaigns.optouts.index'),
            ],
            'can' => [
                'manage' => bouncer()->hasPermission('whatsapp.campaigns.manage'),
                'optouts' => bouncer()->hasPermission('whatsapp.campaigns.optouts'),
            ],
        ]);
    }

    public function list(): JsonResponse
    {
        $this->ensureReady();

        $campaigns = $this->campaigns()->with('session:id,name,phone')->orderByDesc('id')->limit(200)->get();
        $totals = $this->recipientTotals($campaigns->pluck('id')->all());

        return response()->json(['data' => $campaigns->map(fn (Campaign $campaign) => $this->summary($campaign, $totals[$campaign->id] ?? []))->values()]);
    }

    public function create(): View
    {
        if (! CampaignSchema::ready()) {
            return $this->missing();
        }

        return $this->editor(null);
    }

    public function edit(int $id): View|RedirectResponse
    {
        if (! CampaignSchema::ready()) {
            return $this->missing();
        }

        $campaign = $this->find($id);

        if ($campaign->status !== 'draft') {
            return redirect()->route('admin.whatsapp.campaigns.show', $campaign->id);
        }

        return $this->editor($campaign);
    }

    public function show(int $id): View
    {
        if (! CampaignSchema::ready()) {
            return $this->missing();
        }

        $campaign = $this->find($id);

        return view('whatsapp::campaigns.show', [
            'campaign' => $this->summary($campaign, $this->recipientTotals([$campaign->id])[$campaign->id] ?? []),
            'urls' => [
                'data' => route('admin.whatsapp.campaigns.data', $campaign->id),
                'recipients' => route('admin.whatsapp.campaigns.recipients', $campaign->id),
                'pause' => route('admin.whatsapp.campaigns.pause', $campaign->id),
                'resume' => route('admin.whatsapp.campaigns.resume', $campaign->id),
                'cancel' => route('admin.whatsapp.campaigns.cancel', $campaign->id),
                'index' => route('admin.whatsapp.campaigns.index'),
                'edit' => route('admin.whatsapp.campaigns.edit', $campaign->id),
                'lead' => route('admin.leads.view', ['id' => '__ID__']),
            ],
            'can' => ['manage' => bouncer()->hasPermission('whatsapp.campaigns.manage')],
        ]);
    }

    /**
     * Counters of the detail screen.
     */
    public function data(int $id): JsonResponse
    {
        $this->ensureReady();

        $campaign = $this->find($id);
        $totals = $this->recipientTotals([$campaign->id])[$campaign->id] ?? [];

        $messages = CampaignSend::query()
            ->join('whatsapp_campaign_recipients as r', 'r.id', '=', 'whatsapp_campaign_sends.recipient_id')
            ->join('whatsapp_messages as m', 'm.id', '=', 'whatsapp_campaign_sends.message_id')
            ->where('r.campaign_id', $campaign->id)
            ->selectRaw("SUM(m.status IN ('sent','delivered','read')) as sent, SUM(m.status IN ('delivered','read')) as delivered, SUM(m.status = 'read') as `read`, SUM(m.status = 'failed') as failed, SUM(m.status IN ('queued','sending')) as sending")
            ->first();

        return response()->json(['data' => [
            'campaign' => $this->summary($campaign, $totals),
            'counters' => [
                'sent' => (int) ($messages->sent ?? 0),
                'delivered' => (int) ($messages->delivered ?? 0),
                'read' => (int) ($messages->read ?? 0),
                'failed' => (int) ($messages->failed ?? 0),
                'sending' => (int) ($messages->sending ?? 0),
                'replied' => (int) ($totals['replied'] ?? 0),
                'opted_out' => (int) ($totals['opted_out'] ?? 0),
                'handled' => (int) ($totals['handled'] ?? 0),
                'failed_people' => (int) ($totals['failed'] ?? 0),
            ],
        ]]);
    }

    /**
     * The people of a campaign, paginated and searchable (name or phone).
     */
    public function recipients(Request $request, int $id): JsonResponse
    {
        $this->ensureReady();

        $campaign = $this->find($id);
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $digits = preg_replace('/\D/', '', $search);

        $page = CampaignRecipient::query()
            ->from('whatsapp_campaign_recipients as r')
            ->leftJoin('persons as p', 'p.id', '=', 'r.person_id')
            ->leftJoin('leads as l', 'l.id', '=', 'r.lead_id')
            ->where('r.campaign_id', $campaign->id)
            // Names and phones only of the deals the user may see, as everywhere else in the CRM.
            ->when(($pipelineIds = bouncer()->getAllowedPipelineIds()) !== null, fn ($query) => $query->whereIn('l.lead_pipeline_id', $pipelineIds ?: [0]))
            ->when(($userIds = bouncer()->getAuthorizedUserIds()) !== null, fn ($query) => $query->whereIn('l.user_id', $userIds ?: [0]))
            ->when(in_array($status, CampaignRecipient::STATUSES, true), fn ($query) => $query->where('r.status', $status))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('p.name', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->when(strlen($digits) >= 4, fn ($or) => $or->orWhere('r.phone', 'like', '%'.$digits.'%'))))
            ->orderBy('r.id')
            ->select('r.*', 'p.name as person_name', 'l.title as lead_title')
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($row) => [
                'id' => $row->id,
                'phone' => $row->phone,
                'name' => $row->person_name,
                'lead_id' => $row->lead_id,
                'lead_title' => $row->lead_title,
                'status' => $row->status,
                'step' => (int) $row->step,
                'next_send_at' => $row->next_send_at?->setTimezone(config('app.timezone'))->format('d/m/Y H:i'),
                'replied_at' => $row->replied_at?->setTimezone(config('app.timezone'))->format('d/m/Y H:i'),
                'error' => $row->error,
            ])->values(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Approved templates of an official number that a campaign can send.
     */
    public function templates(Request $request): JsonResponse
    {
        $this->ensureReady();

        $session = $this->sessions()->whereKey((int) $request->query('session_id'))->firstOrFail();

        try {
            $templates = collect(CloudTemplateController::approved($session))->where('supported', true);
        } catch (CloudApiException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        $customNames = collect(TemplateVariables::customFields())->pluck('name', 'code')->all();

        return response()->json(['data' => $templates->map(function (array $template) use ($customNames) {
            $sources = TemplateVariableMap::sourcesFor($template['name'], $template['language']);

            return [
                'name' => $template['name'],
                'language' => $template['language'],
                'category' => $template['category'],
                'body' => $template['body'],
                'variables' => $template['variables'],
                'mapped' => $template['variables'] === 0 || count($sources) === $template['variables'],
                'sources' => array_map(fn ($source) => TemplateVariables::label($source, $customNames), $sources),
            ];
        })->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureReady();

        $campaign = Campaign::query()->create($this->validated($request) + [
            'status' => 'draft',
            'created_by' => auth()->guard('user')->id(),
        ]);

        return response()->json(['data' => $this->editable($campaign)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->ensureReady();

        $campaign = $this->draft($id);
        $campaign->update($this->validated($request));

        return response()->json(['data' => $this->editable($campaign->refresh())]);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->ensureReady();

        $this->draft($id)->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Saves the filters and builds the audience again (manual removals are kept).
     */
    public function audience(Request $request, int $id): JsonResponse
    {
        $this->ensureReady();

        $campaign = $this->draft($id);

        $data = $request->validate([
            'filters' => ['nullable', 'array'],
            'exclude_active' => ['nullable', 'boolean'],
        ]);

        // The filters are saved and the people rebuilt in one go, with the campaign locked as a draft.
        $stats = DB::transaction(function () use ($campaign, $data) {
            $locked = $this->lockedDraft($campaign->id);
            $locked->filters = Audience::cleanFilters((array) ($data['filters'] ?? []));
            $locked->exclude_active = (bool) ($data['exclude_active'] ?? $locked->exclude_active);
            $locked->save();

            return (new Audience($locked))->rebuild();
        });

        return response()->json(['data' => $stats]);
    }

    public function removeRecipient(int $id, int $recipientId): JsonResponse
    {
        return $this->setRemoved($id, $recipientId, true);
    }

    public function restoreRecipient(int $id, int $recipientId): JsonResponse
    {
        return $this->setRemoved($id, $recipientId, false);
    }

    /**
     * Starts sending. The audience is built again first: if it changed since the confirmation
     * (another campaign started, someone opted out...), the user confirms the new number.
     */
    public function start(Request $request, int $id): JsonResponse
    {
        $this->ensureReady();

        $campaign = $this->draft($id);
        $expected = $request->validate(['expected' => ['required', 'integer', 'min:0']])['expected'];

        $session = $campaign->session_id ? $this->sessions()->whereKey($campaign->session_id)->first() : null;

        abort_if($session === null, 422, trans('whatsapp::app.campaigns.errors.no_session'));
        abort_if($campaign->stepList() === [], 422, trans('whatsapp::app.campaigns.errors.no_steps'));

        try {
            $approved = collect(CloudTemplateController::approved($session));
        } catch (CloudApiException $exception) {
            abort(502, $exception->getMessage());
        }

        $steps = [];

        foreach ($campaign->stepList() as $index => $step) {
            $template = $approved->first(fn ($item) => $item['name'] === ($step['name'] ?? null) && $item['language'] === ($step['language'] ?? null));

            abort_if($template === null || ! $template['supported'], 422, trans('whatsapp::app.campaigns.errors.template_unavailable', ['step' => $index + 1]));

            // A variable without a saved meaning would go out empty: the campaign does not start.
            abort_if(
                $template['variables'] > 0 && count(TemplateVariableMap::sourcesFor($template['name'], $template['language'])) !== $template['variables'],
                422,
                trans('whatsapp::app.campaigns.errors.template_unmapped', ['step' => $index + 1]),
            );

            $steps[] = [
                'name' => $template['name'],
                'language' => $template['language'],
                'body' => $template['body'],
                'variables' => $template['variables'],
                'delay_days' => $index === 0 ? 0 : max(1, (int) ($step['delay_days'] ?? 1)),
            ];
        }

        // Rebuild and start in one transaction, with the campaign locked: a second "Start" or a
        // rebuild from another tab waits, then finds the campaign no longer a draft.
        $changed = DB::transaction(function () use ($campaign, $expected, $steps) {
            $locked = $this->lockedDraft($campaign->id);
            $audience = (new Audience($locked))->rebuild();

            abort_if($audience['eligible'] === 0, 422, trans('whatsapp::app.campaigns.errors.empty_audience'));

            if ($audience['eligible'] !== (int) $expected) {
                return $audience;
            }

            Campaign::query()->whereKey($locked->id)->update([
                'steps' => json_encode($steps),
                'status' => 'running',
                'started_at' => now(),
                'pause_reason' => null,
                'updated_at' => now(),
            ]);

            return null;
        });

        if ($changed !== null) {
            return response()->json([
                'message' => trans('whatsapp::app.campaigns.errors.audience_changed', ['count' => $changed['eligible']]),
                'audience' => $changed,
            ], 409);
        }

        return response()->json(['data' => $this->summary($campaign->refresh(), $this->recipientTotals([$campaign->id])[$campaign->id] ?? [])]);
    }

    public function pause(int $id): JsonResponse
    {
        return $this->transition($id, ['running'], ['status' => 'paused', 'pause_reason' => trans('whatsapp::app.campaigns.paused_by', ['name' => auth()->guard('user')->user()->name])]);
    }

    public function resume(int $id): JsonResponse
    {
        return $this->transition($id, ['paused'], ['status' => 'running', 'pause_reason' => null, 'resumed_at' => now()]);
    }

    public function cancel(int $id): JsonResponse
    {
        return $this->transition($id, ['running', 'paused'], ['status' => 'canceled', 'finished_at' => now()]);
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $changes
     */
    private function transition(int $id, array $from, array $changes): JsonResponse
    {
        $this->ensureReady();

        $campaign = $this->find($id);

        $updated = Campaign::query()->whereKey($campaign->id)->whereIn('status', $from)->update($changes + ['updated_at' => now()]);

        abort_if($updated !== 1, 409, trans('whatsapp::app.campaigns.errors.wrong_status'));

        return response()->json(['data' => $this->summary($campaign->refresh(), $this->recipientTotals([$campaign->id])[$campaign->id] ?? [])]);
    }

    private function setRemoved(int $id, int $recipientId, bool $removed): JsonResponse
    {
        $this->ensureReady();

        $campaign = $this->draft($id);

        $recipient = DB::transaction(function () use ($campaign, $recipientId, $removed) {
            $this->lockedDraft($campaign->id);

            $recipient = CampaignRecipient::query()->where('campaign_id', $campaign->id)->findOrFail($recipientId);
            $recipient->status = $removed ? 'removed' : 'pending';
            $recipient->save();

            return $recipient;
        });

        return response()->json(['data' => ['id' => $recipient->id, 'status' => $recipient->status]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $sessionIds = $this->sessions()->pluck('id')->all();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'session_id' => ['nullable', 'integer', 'in:'.implode(',', $sessionIds ?: [0])],
            'filters' => ['nullable', 'array'],
            'exclude_active' => ['nullable', 'boolean'],
            'steps' => ['nullable', 'array', 'max:'.Campaign::MAX_STEPS],
            'steps.*.name' => ['required', 'string', 'max:512'],
            'steps.*.language' => ['required', 'string', 'max:20'],
            'steps.*.delay_days' => ['nullable', 'integer', 'min:1', 'max:60'],
            'daily_cap' => ['required', 'integer', 'min:1', 'max:1000'],
            'window_start' => ['required', 'date_format:H:i'],
            'window_end' => ['required', 'date_format:H:i', 'after:window_start'],
            'optout_text' => ['required', 'string', 'min:2', 'max:60'],
        ], ['window_end.after' => trans('whatsapp::app.campaigns.errors.window_order')]);

        $data['filters'] = Audience::cleanFilters((array) ($data['filters'] ?? []));
        $data['exclude_active'] = (bool) ($data['exclude_active'] ?? true);
        $data['optout_text'] = trim($data['optout_text']);
        $data['steps'] = array_values(array_map(fn ($step, $index) => [
            'name' => (string) $step['name'],
            'language' => (string) $step['language'],
            'delay_days' => $index === 0 ? 0 : max(1, (int) ($step['delay_days'] ?? 1)),
        ], (array) ($data['steps'] ?? []), array_keys((array) ($data['steps'] ?? []))));

        return $data;
    }

    private function editor(?Campaign $campaign): View
    {
        $allowedPipelines = bouncer()->getAllowedPipelineIds();

        $pipelines = DB::table('lead_pipelines')
            ->when($allowedPipelines !== null, fn ($query) => $query->whereIn('id', $allowedPipelines ?: [0]))
            ->orderBy('name')
            ->get(['id', 'name']);

        $stages = DB::table('lead_pipeline_stages')->whereIn('lead_pipeline_id', $pipelines->pluck('id'))->orderBy('sort_order')->get(['id', 'name', 'code', 'lead_pipeline_id'])->groupBy('lead_pipeline_id');

        // Lost reasons: the standard list plus the free texts already used, compared without case and spaces.
        $reasons = DB::table('lead_lost_reasons')->pluck('name')
            ->merge(DB::table('leads')->whereNotNull('lost_reason')->where('lost_reason', '!=', '')->distinct()->limit(300)->pluck('lost_reason'))
            ->map(fn ($reason) => trim((string) $reason))
            ->filter()
            ->unique(fn ($reason) => Audience::reasonKey($reason))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return view('whatsapp::campaigns.edit', [
            'campaign' => $campaign !== null ? $this->editable($campaign) : null,
            'defaults' => [
                'name' => '', 'session_id' => null, 'filters' => Audience::cleanFilters([]), 'exclude_active' => true,
                'steps' => [], 'daily_cap' => 40, 'window_start' => '09:00', 'window_end' => '18:00',
                'optout_text' => trans('whatsapp::app.campaigns.default_optout'),
            ],
            'options' => [
                'sessions' => $this->sessions()->orderBy('id')->get(['id', 'name', 'phone', 'status'])->map(fn (Session $session) => [
                    'id' => $session->id, 'name' => $session->name ?: $session->phone, 'phone' => $session->phone, 'online' => $session->status === 'WORKING',
                ])->values(),
                'pipelines' => $pipelines->map(fn ($pipeline) => [
                    'id' => (int) $pipeline->id,
                    'name' => $pipeline->name,
                    'stages' => ($stages[$pipeline->id] ?? collect())->map(fn ($stage) => ['id' => (int) $stage->id, 'name' => $stage->name, 'code' => $stage->code])->values()->all(),
                ])->values(),
                'tags' => DB::table('tags')->orderBy('name')->get(['id', 'name'])->map(fn ($tag) => ['id' => (int) $tag->id, 'name' => $tag->name])->values(),
                'sources' => DB::table('lead_sources')->orderBy('name')->get(['id', 'name'])->map(fn ($source) => ['id' => (int) $source->id, 'name' => $source->name])->values(),
                'lost_reasons' => $reasons,
                'max_steps' => Campaign::MAX_STEPS,
            ],
            'urls' => [
                'store' => route('admin.whatsapp.campaigns.store'),
                'update' => route('admin.whatsapp.campaigns.update', ['id' => '__ID__']),
                'delete' => route('admin.whatsapp.campaigns.delete', ['id' => '__ID__']),
                'audience' => route('admin.whatsapp.campaigns.audience', ['id' => '__ID__']),
                'recipients' => route('admin.whatsapp.campaigns.recipients', ['id' => '__ID__']),
                'remove' => route('admin.whatsapp.campaigns.recipients.remove', ['id' => '__ID__', 'recipientId' => '__RID__']),
                'restore' => route('admin.whatsapp.campaigns.recipients.restore', ['id' => '__ID__', 'recipientId' => '__RID__']),
                'start' => route('admin.whatsapp.campaigns.start', ['id' => '__ID__']),
                'templates' => route('admin.whatsapp.campaigns.templates'),
                'show' => route('admin.whatsapp.campaigns.show', ['id' => '__ID__']),
                'edit' => route('admin.whatsapp.campaigns.edit', ['id' => '__ID__']),
                'index' => route('admin.whatsapp.campaigns.index'),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function editable(Campaign $campaign): array
    {
        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'session_id' => $campaign->session_id,
            'filters' => Audience::cleanFilters((array) $campaign->filters),
            'exclude_active' => (bool) $campaign->exclude_active,
            'steps' => array_map(fn ($step) => [
                'name' => $step['name'] ?? '',
                'language' => $step['language'] ?? '',
                'delay_days' => (int) ($step['delay_days'] ?? 0),
            ], $campaign->stepList()),
            'daily_cap' => (int) $campaign->daily_cap,
            'window_start' => $campaign->window_start,
            'window_end' => $campaign->window_end,
            'optout_text' => $campaign->optout_text,
            'audience' => $campaign->audience,
            'status' => $campaign->status,
        ];
    }

    /**
     * @param  array<string, int>  $totals  recipients per status
     * @return array<string, mixed>
     */
    private function summary(Campaign $campaign, array $totals): array
    {
        $people = array_sum($totals) - ($totals['removed'] ?? 0);

        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'status' => $campaign->status,
            'status_label' => trans('whatsapp::app.campaigns.statuses.'.$campaign->status),
            'pause_reason' => $campaign->pause_reason,
            'session' => $campaign->session?->name ?: $campaign->session?->phone,
            'steps' => count($campaign->stepList()),
            'people' => $people,
            'reached' => (int) ($totals['_reached'] ?? 0),
            'in_sequence' => ($totals['pending'] ?? 0) + ($totals['active'] ?? 0),
            'totals' => array_filter($totals, fn ($key) => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY),
            'daily_cap' => (int) $campaign->daily_cap,
            'sent_today' => $campaign->session_id ? ($this->sentToday[(int) $campaign->session_id] ??= CampaignRunner::sentInLastDay((int) $campaign->session_id)) : 0,
            'window' => $campaign->window_start.'–'.$campaign->window_end,
            'started_at' => $campaign->started_at?->setTimezone(config('app.timezone'))->format('d/m/Y H:i'),
            'finished_at' => $campaign->finished_at?->setTimezone(config('app.timezone'))->format('d/m/Y H:i'),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, int>> campaign id => status => count (and "_reached")
     */
    private function recipientTotals(array $ids): array
    {
        $totals = [];

        if ($ids === []) {
            return $totals;
        }

        $rows = CampaignRecipient::query()
            ->whereIn('campaign_id', $ids)
            ->groupBy('campaign_id', 'status')
            ->selectRaw('campaign_id, status, COUNT(*) as total, SUM(step > 0) as reached')
            ->get();

        foreach ($rows as $row) {
            $totals[$row->campaign_id][$row->status] = (int) $row->total;
            $totals[$row->campaign_id]['_reached'] = ($totals[$row->campaign_id]['_reached'] ?? 0) + (int) $row->reached;
        }

        return $totals;
    }

    /**
     * Official numbers the logged user may use.
     *
     * @return Builder<Session>
     */
    private function sessions(): Builder
    {
        return Session::query()
            ->where('channel', 'cloud')
            ->when(($ids = bouncer()->getAllowedSessionIds()) !== null, fn ($query) => $query->whereIn('id', $ids ?: [0]));
    }

    /**
     * Campaigns of the numbers the logged user may use.
     *
     * @return Builder<Campaign>
     */
    private function campaigns(): Builder
    {
        $ids = bouncer()->getAllowedSessionIds();
        $manage = bouncer()->hasPermission('whatsapp.campaigns.manage');

        // A draft without a number yet is visible to who may manage campaigns, so it can be finished.
        return Campaign::query()->when($ids !== null || ! $manage, fn ($query) => $query->where(fn ($inner) => $inner
            ->where(fn ($numbered) => $numbered->whereNotNull('session_id')->when($ids !== null, fn ($allowed) => $allowed->whereIn('session_id', $ids ?: [0])))
            ->when($manage, fn ($or) => $or->orWhere(fn ($draft) => $draft->whereNull('session_id')->where('status', 'draft')))));
    }

    private function find(int $id): Campaign
    {
        return $this->campaigns()->with('session')->findOrFail($id);
    }

    private function draft(int $id): Campaign
    {
        $campaign = $this->find($id);

        abort_if($campaign->status !== 'draft', 409, trans('whatsapp::app.campaigns.errors.not_draft'));

        return $campaign;
    }

    /**
     * The campaign row, locked until the end of the current transaction, still a draft.
     */
    private function lockedDraft(int $id): Campaign
    {
        $campaign = Campaign::query()->whereKey($id)->lockForUpdate()->first();

        abort_if($campaign === null || $campaign->status !== 'draft', 409, trans('whatsapp::app.campaigns.errors.not_draft'));

        return $campaign;
    }

    private function ensureReady(): void
    {
        abort_unless(CampaignSchema::ready(), 503, trans('whatsapp::app.campaigns.missing_tables'));
    }

    private function missing(): View
    {
        return view('whatsapp::campaigns.missing');
    }
}
