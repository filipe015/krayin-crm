<?php

namespace Webkul\Admin\Http\Controllers\Lead;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Prettus\Repository\Criteria\RequestCriteria;
use Webkul\Admin\DataGrids\Lead\LeadDataGrid;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Http\Requests\LeadForm;
use Webkul\Admin\Support\LeadCustomFieldFilters;
use Webkul\Admin\Http\Requests\MassDestroyRequest;
use Webkul\Admin\Http\Requests\MassUpdateRequest;
use Webkul\Admin\Http\Resources\LeadResource;
use Webkul\Admin\Http\Resources\StageResource;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Helpers\MagicAI;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\ProductRepository;
use Webkul\Lead\Repositories\SourceRepository;
use Webkul\Lead\Repositories\StageRepository;
use Webkul\Lead\Repositories\TypeRepository;
use Webkul\Lead\Services\MagicAIService;
use Webkul\Quote\Repositories\QuoteItemRepository;
use Webkul\Quote\Repositories\QuoteRepository;
use Webkul\Tag\Repositories\TagRepository;
use Webkul\User\Repositories\UserRepository;

class LeadController extends Controller
{
    /**
     * Const variable for supported types.
     */
    const SUPPORTED_TYPES = 'pdf,bmp,jpeg,jpg,png,webp';

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected UserRepository $userRepository,
        protected AttributeRepository $attributeRepository,
        protected SourceRepository $sourceRepository,
        protected TypeRepository $typeRepository,
        protected PipelineRepository $pipelineRepository,
        protected StageRepository $stageRepository,
        protected LeadRepository $leadRepository,
        protected ProductRepository $productRepository,
        protected QuoteItemRepository $quoteItemRepository,
        protected QuoteRepository $quoteRepository,
        protected PersonRepository $personRepository
    ) {
        request()->request->add(['entity_type' => 'leads']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if (request()->ajax()) {
            return datagrid(LeadDataGrid::class)->process();
        }

        // A pipeline the user may not use is not found: they get their first allowed one, or nothing if there is none.
        $pipeline = (request('pipeline_id') ? $this->pipelineRepository->find(request('pipeline_id')) : null)
            ?: $this->pipelineRepository->getDefaultPipeline();

        abort_if(! $pipeline, 403, trans('admin::app.errors.401.description'));

        return view('admin::leads.index', [
            'pipeline' => $pipeline,
            'columns' => $this->getKanbanColumns(),
        ]);
    }

    /**
     * Returns a listing of the resource.
     */
    public function get(): JsonResponse
    {
        $pipeline = (request()->query('pipeline_id') ? $this->pipelineRepository->find(request()->query('pipeline_id')) : null)
            ?: $this->pipelineRepository->getDefaultPipeline();

        abort_if(! $pipeline, 403, trans('admin::app.errors.401.description'));

        if (request()->query('pipeline_stage_id')) {
            $stages = $pipeline->stages->where('id', request()->query('pipeline_stage_id'));
        } else {
            $stages = $pipeline->stages;

            // Won and lost deals leave the board; "show_closed" brings those columns back.
            if (! request()->boolean('show_closed')) {
                $stages = $stages->reject(fn ($stage) => in_array($stage->code, ['won', 'lost']));
            }
        }

        $createdAtRange = $this->extractCreatedAtRange();

        // Cards per column and per request: the board asks for a few and loads more while scrolling.
        $perPage = min(max((int) request()->query('limit', 50), 1), 100);

        foreach ($stages as $stage) {
            /**
             * We have to create a new instance of the lead repository every time, which is
             * why we're not using the injected one.
             */
            $query = app(LeadRepository::class)
                ->pushCriteria(app(RequestCriteria::class))
                ->where([
                    'lead_pipeline_id' => $pipeline->id,
                    'lead_pipeline_stage_id' => $stage->id,
                ]);

            $userIds = bouncer()->getAuthorizedUserIds();

            if ($userIds !== null) {
                $query->whereIn('leads.user_id', $userIds);
            }

            if ($createdAtRange) {
                $query->whereBetween('leads.created_at', $createdAtRange);
            }

            LeadCustomFieldFilters::apply($query, request()->query('cf'));

            $stage->lead_value = (clone $query)->sum('lead_value');

            $data[$stage->sort_order] = (new StageResource($stage))->jsonSerialize();

            $data[$stage->sort_order]['leads'] = [
                'data' => LeadResource::collection($paginator = $query->with([
                    'tags',
                    'type',
                    'source',
                    'user',
                    'person',
                    'person.organization',
                    'pipeline',
                    'pipeline.stages',
                    'stage',
                    'attribute_values',
                ])->orderBy('updated_at', 'desc')->paginate($perPage)),

                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'from' => $paginator->firstItem(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'to' => $paginator->lastItem(),
                    'total' => $paginator->total(),
                ],
            ];
        }

        return response()->json($data);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): View
    {
        $attributes = $this->attributeRepository
            ->where('entity_type', 'leads')
            ->where(function ($query) {
                $query->whereIn('code', ['description', 'title', 'lead_value', 'lead_type_id', 'lead_source_id', 'expected_close_date', 'user_id'])
                    ->orWhere('is_user_defined', 1);
            })
            ->orderBy('sort_order', 'asc')
            ->get();

        return view('admin::leads.create', compact('attributes'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(LeadForm $request): RedirectResponse|JsonResponse
    {
        Event::dispatch('lead.create.before');

        $data = $request->all();

        $data['status'] = 1;

        if (! empty($data['lead_pipeline_stage_id'])) {
            $stage = $this->stageRepository->findOrFail($data['lead_pipeline_stage_id']);

            $data['lead_pipeline_id'] = $stage->lead_pipeline_id;
        } else {
            if (empty($data['lead_pipeline_id'])) {
                $pipeline = $this->pipelineRepository->getDefaultPipeline();

                $data['lead_pipeline_id'] = $pipeline->id;
            } else {
                $pipeline = $this->pipelineRepository->findOrFail($data['lead_pipeline_id']);
            }

            $stage = $pipeline->stages()->first();

            $data['lead_pipeline_stage_id'] = $stage->id;
        }

        if (in_array($stage->code, ['won', 'lost'])) {
            $data['closed_at'] = Carbon::now();
        }

        $lead = $this->leadRepository->create($data);

        if (request()->ajax()) {
            return response()->json([
                'message' => trans('admin::app.leads.create-success'),
                'data' => new LeadResource($lead),
            ]);
        }

        Event::dispatch('lead.create.after', $lead);

        session()->flash('success', trans('admin::app.leads.create-success'));

        if (! empty($data['lead_pipeline_id'])) {
            $params['pipeline_id'] = $data['lead_pipeline_id'];
        }

        return redirect()->route('admin.leads.index', $params ?? []);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(int $id): View|RedirectResponse
    {
        $lead = $this->leadRepository->findOrFail($id);

        if (! $this->canAccessLead($lead)) {
            return redirect()->route('admin.leads.index');
        }

        $attributes = $this->attributeRepository
            ->where('entity_type', 'leads')
            ->where(function ($query) {
                $query->whereIn('code', ['description', 'title', 'lead_value', 'lead_type_id', 'lead_source_id', 'expected_close_date', 'user_id'])
                    ->orWhere('is_user_defined', 1);
            })
            ->orderBy('sort_order', 'asc')
            ->get();

        return view('admin::leads.edit', compact('lead', 'attributes'));
    }

    /**
     * Display a resource.
     */
    public function view(int $id)
    {
        $lead = $this->leadRepository->findOrFail($id);

        if (! $this->canAccessLead($lead)) {
            return redirect()->route('admin.leads.index');
        }

        return view('admin::leads.view', compact('lead'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(LeadForm $request, int $id): RedirectResponse|JsonResponse
    {
        if (! $this->canAccessLead($this->leadRepository->findOrFail($id))) {
            if (request()->ajax()) {
                return $this->forbiddenLeadResponse();
            }

            return redirect()->route('admin.leads.index');
        }

        Event::dispatch('lead.update.before', $id);

        $data = $request->all();

        if (isset($data['lead_pipeline_stage_id'])) {
            $stage = $this->stageRepository->findOrFail($data['lead_pipeline_stage_id']);

            $data['lead_pipeline_id'] = $stage->lead_pipeline_id;
        } else {
            $pipeline = $this->pipelineRepository->getDefaultPipeline();

            $stage = $pipeline->stages()->first();

            $data['lead_pipeline_id'] = $pipeline->id;

            $data['lead_pipeline_stage_id'] = $stage->id;
        }

        $lead = $this->leadRepository->update($data, $id);

        Event::dispatch('lead.update.after', $lead);

        if (request()->ajax()) {
            return response()->json([
                'message' => trans('admin::app.leads.update-success'),
            ]);
        }

        session()->flash('success', trans('admin::app.leads.update-success'));

        if (request()->has('closed_at')) {
            return redirect()->back();
        } else {
            return redirect()->route('admin.leads.index', $data['lead_pipeline_id']);
        }
    }

    /**
     * Update the lead attributes.
     */
    public function updateAttributes(int $id)
    {
        if (! $this->canAccessLead($this->leadRepository->findOrFail($id))) {
            return $this->forbiddenLeadResponse();
        }

        $data = request()->all();

        $attributes = $this->attributeRepository->findWhere([
            'entity_type' => 'leads',
            ['code', 'NOTIN', ['title', 'description']],
        ]);

        Event::dispatch('lead.update.before', $id);

        $lead = $this->leadRepository->update($data, $id, $attributes);

        Event::dispatch('lead.update.after', $lead);

        return response()->json([
            'message' => trans('admin::app.leads.update-success'),
        ]);
    }

    /**
     * Lists the attributes shown in the lead's "About Lead" section (code, name,
     * is_required only), used to build the per-user visibility preference menu.
     * Read-only — any authenticated admin user can list these, no Settings
     * permission required, since this only powers their own display preference.
     */
    public function attributesList(): JsonResponse
    {
        $attributes = $this->attributeRepository->findWhere([
            'entity_type' => 'leads',
            ['code', 'NOTIN', ['title', 'description', 'lead_pipeline_id', 'lead_pipeline_stage_id']],
        ])->map(fn ($attribute) => [
            'code'        => $attribute->code,
            'name'        => $attribute->name,
            'is_required' => (bool) $attribute->is_required,
        ])->values();

        return response()->json([
            'data' => $attributes,
        ]);
    }

    /**
     * Update the lead stage.
     */
    public function updateStage(int $id)
    {
        $this->validate(request(), [
            'lead_pipeline_stage_id' => 'required',
        ]);

        $lead = $this->leadRepository->findOrFail($id);

        if (! $this->canAccessLead($lead)) {
            return $this->forbiddenLeadResponse();
        }

        $stage = $lead->pipeline->stages()
            ->where('id', request()->input('lead_pipeline_stage_id'))
            ->firstOrFail();

        Event::dispatch('lead.update.before', $id);

        $payload = request()->merge([
            'entity_type' => 'leads',
            'lead_pipeline_stage_id' => $stage->id,
        ])->only([
            'closed_at',
            'lead_value',
            'lost_reason',
            'lead_pipeline_stage_id',
            'entity_type',
        ]);

        if ($stage->code === 'lost') {
            // The loss date is always "now" and the reason comes from the pipeline's list (Configurações → Motivos de perda).
            unset($payload['closed_at']);

            $payload = array_merge(
                Arr::except($payload, ['lost_reason']),
                \Webkul\Lead\Models\LostReason::resolve($lead->lead_pipeline_id, request()->input('lost_reason_id'), request()->input('lost_reason')),
            );
        }

        $lead = $this->leadRepository->update($payload, $id, ['lead_pipeline_stage_id']);

        Event::dispatch('lead.update.after', $lead);

        return response()->json([
            'message' => trans('admin::app.leads.update-success'),
        ]);
    }

    /**
     * Search person results.
     */
    public function search(): AnonymousResourceCollection
    {
        $userIds = bouncer()->getAuthorizedUserIds();

        if ($userIds !== null) {
            $results = $this->leadRepository
                ->pushCriteria(app(RequestCriteria::class))
                ->findWhereIn('user_id', $userIds);
        } else {
            $results = $this->leadRepository
                ->pushCriteria(app(RequestCriteria::class))
                ->all();
        }

        return LeadResource::collection($results);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        if (! $this->canAccessLead($this->leadRepository->findOrFail($id))) {
            return $this->forbiddenLeadResponse();
        }

        try {
            Event::dispatch('lead.delete.before', $id);

            $this->leadRepository->delete($id);

            Event::dispatch('lead.delete.after', $id);

            return response()->json([
                'message' => trans('admin::app.leads.destroy-success'),
            ]);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.leads.destroy-failed'),
            ], 400);
        }
    }

    /**
     * Mass update the specified resources.
     */
    public function massUpdate(MassUpdateRequest $massUpdateRequest): JsonResponse
    {
        // Deals outside this user's view (individual/group) are skipped.
        $leads = $this->leadRepository->findWhereIn('id', $massUpdateRequest->input('indices'))
            ->filter(fn ($lead) => $this->canAccessLead($lead));

        // "lost:<id>" = the lost stage with that standard reason (the datagrid offers one option per reason).
        $value = (string) $massUpdateRequest->input('value');
        $reasonId = null;

        if (str_starts_with($value, 'lost:')) {
            $reasonId = (int) substr($value, 5);
            $value = null;
        }

        try {
            $updated = 0;

            foreach ($leads as $lead) {
                $stage = $value !== null
                    ? $lead->pipeline->stages()->where('id', $value)->first()
                    : $lead->pipeline->stages()->where('code', 'lost')->first();

                // A stage of another pipeline is never a valid target for this deal.
                if (! $stage) {
                    continue;
                }

                $payload = ['entity_type' => 'leads', 'lead_pipeline_stage_id' => $stage->id];

                if ($stage->code === 'lost') {
                    $payload = array_merge($payload, \Webkul\Lead\Models\LostReason::resolve($lead->lead_pipeline_id, $reasonId));
                }

                Event::dispatch('lead.update.before', $lead->id);

                $lead = $this->leadRepository->update($payload, $lead->id, ['lead_pipeline_stage_id']);

                Event::dispatch('lead.update.after', $lead);

                $updated++;
            }

            if ($updated === 0) {
                return response()->json(['message' => trans('admin::app.leads.update-failed')], 400);
            }

            return response()->json([
                'message' => trans('admin::app.leads.update-success'),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first()], 422);
        } catch (\Exception $th) {
            report($th);

            return response()->json([
                'message' => trans('admin::app.leads.update-failed'),
            ], 400);
        }
    }

    /**
     * Mass delete the specified resources.
     */
    public function massDestroy(MassDestroyRequest $massDestroyRequest): JsonResponse
    {
        // Deals outside this user's view (individual/group) are skipped.
        $leads = $this->leadRepository->findWhereIn('id', $massDestroyRequest->input('indices'))
            ->filter(fn ($lead) => $this->canAccessLead($lead));

        if ($leads->isEmpty()) {
            return $this->forbiddenLeadResponse();
        }

        try {
            foreach ($leads as $lead) {
                Event::dispatch('lead.delete.before', $lead->id);

                $this->leadRepository->delete($lead->id);

                Event::dispatch('lead.delete.after', $lead->id);
            }

            return response()->json([
                'message' => trans('admin::app.leads.destroy-success'),
            ]);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.leads.destroy-failed'),
            ]);
        }
    }

    /**
     * Attach product to lead.
     */
    public function addProduct(int $leadId): JsonResponse
    {
        if (! $this->canAccessLead($this->leadRepository->findOrFail($leadId))) {
            return $this->forbiddenLeadResponse();
        }

        $product = $this->productRepository->updateOrCreate(
            [
                'lead_id' => $leadId,
                'product_id' => request()->input('product_id'),
            ],
            array_merge(
                request()->all(),
                [
                    'lead_id' => $leadId,
                    'amount' => request()->input('price') * request()->input('quantity'),
                ],
            )
        );

        return response()->json([
            'data' => $product,
            'message' => trans('admin::app.leads.update-success'),
        ]);
    }

    /**
     * Remove product attached to lead.
     */
    public function removeProduct(int $id): JsonResponse
    {
        if (! $this->canAccessLead($this->leadRepository->findOrFail($id))) {
            return $this->forbiddenLeadResponse();
        }

        try {
            Event::dispatch('lead.product.delete.before', $id);

            $this->productRepository->deleteWhere([
                'lead_id' => $id,
                'product_id' => request()->input('product_id'),
            ]);

            Event::dispatch('lead.product.delete.after', $id);

            return response()->json([
                'message' => trans('admin::app.leads.destroy-success'),
            ]);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.leads.destroy-failed'),
            ]);
        }
    }

    /**
     * Whether the logged user may see/act on this deal (individual/group view).
     * null from the bouncer = no restriction; an array (possibly empty) = only those owners.
     */
    private function canAccessLead($lead): bool
    {
        $userIds = bouncer()->getAuthorizedUserIds();

        return $userIds === null || in_array($lead->user_id, $userIds);
    }

    private function forbiddenLeadResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('admin::app.errors.401.description'),
        ], 403);
    }

    /**
     * Extract the `created_at` date range from the request and strip it from
     * `search`/`searchFields` before `RequestCriteria` parses them. This is necessary
     * because RequestCriteria splits search pairs on `:`, which would break on a time
     * component (e.g. `00:00:00`) if we let it handle the range itself.
     */
    private function extractCreatedAtRange(): ?array
    {
        $search = request()->query('search', '');

        if (! preg_match('/created_at:([^;]*)/', $search, $matches)) {
            return null;
        }

        [$from, $to] = array_pad(explode(',', $matches[1]), 2, null);

        request()->query->set('search', preg_replace('/created_at:[^;]*;?/', '', $search));
        request()->query->set('searchFields', preg_replace('/created_at:[^;]*;?/', '', request()->query('searchFields', '')));

        if (! $from || ! $to) {
            return null;
        }

        return [$from.' 00:00:00', $to.' 23:59:59'];
    }

    /**
     * Existing values of a custom field (cf_<id>), for the filter drawer.
     */
    public function customFieldValues(): JsonResponse
    {
        $data = request()->validate(['field' => ['required', 'regex:/^cf_\d+$/']]);

        return response()->json(LeadCustomFieldFilters::values($data['field']));
    }

    /**
     * Kanban lookup.
     */
    public function kanbanLookup()
    {
        $params = $this->validate(request(), [
            'column' => ['required'],
            'search' => ['required', 'min:2'],
        ]);

        /**
         * Finding the first column from the collection.
         */
        $column = collect($this->getKanbanColumns())->where('index', $params['column'])->firstOrFail();

        /**
         * Fetching on the basis of column options.
         */
        return app($column['filterable_options']['repository'])
            ->select([$column['filterable_options']['column']['label'].' as label', $column['filterable_options']['column']['value'].' as value'])
            ->where($column['filterable_options']['column']['label'], 'LIKE', '%'.$params['search'].'%')
            ->get()
            ->map
            ->only('label', 'value');
    }

    /**
     * Get columns for the kanban view.
     */
    private function getKanbanColumns(): array
    {
        return [
            [
                'index' => 'id',
                'label' => trans('admin::app.leads.index.kanban.columns.id'),
                'type' => 'integer',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => null,
                'filterable_options' => [],
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'lead_value',
                'label' => trans('admin::app.leads.index.kanban.columns.lead-value'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => null,
                'filterable_options' => [],
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'user_id',
                'label' => trans('admin::app.leads.index.kanban.columns.sales-person'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => 'searchable_dropdown',
                'filterable_options' => [
                    'repository' => UserRepository::class,
                    'column' => [
                        'label' => 'name',
                        'value' => 'id',
                    ],
                ],
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'person.id',
                'label' => trans('admin::app.leads.index.kanban.columns.contact-person'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_options' => [],
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
                'filterable_type' => 'searchable_dropdown',
                'filterable_options' => [
                    'repository' => PersonRepository::class,
                    'column' => [
                        'label' => 'name',
                        'value' => 'id',
                    ],
                ],
            ],
            [
                'index' => 'lead_type_id',
                'label' => trans('admin::app.leads.index.kanban.columns.lead-type'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => 'dropdown',
                'filterable_options' => $this->typeRepository->all(['name as label', 'id as value'])->toArray(),
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'lead_source_id',
                'label' => trans('admin::app.leads.index.kanban.columns.source'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_type' => 'dropdown',
                'filterable_options' => $this->sourceRepository->all(['name as label', 'id as value'])->toArray(),
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
            ],
            [
                'index' => 'tags.name',
                'label' => trans('admin::app.leads.index.kanban.columns.tags'),
                'type' => 'string',
                'searchable' => false,
                'search_field' => 'in',
                'filterable' => true,
                'filterable_options' => [],
                'allow_multiple_values' => true,
                'sortable' => true,
                'visibility' => true,
                'filterable_type' => 'searchable_dropdown',
                'filterable_options' => [
                    'repository' => TagRepository::class,
                    'column' => [
                        'label' => 'name',
                        'value' => 'name',
                    ],
                ],
            ],
            [
                'index' => 'created_at',
                'label' => trans('admin::app.leads.index.kanban.columns.created-at'),
                'type' => 'date',
                'searchable' => false,
                'search_field' => 'between',
                'filterable' => true,
                'filterable_type' => 'date_range',
                'filterable_options' => [],
                'allow_multiple_values' => false,
                'sortable' => true,
                'visibility' => true,
            ],
            ...LeadCustomFieldFilters::columns(),
        ];
    }

    /**
     * Create lead with specified AI.
     */
    public function createByAI()
    {
        $leadData = [];

        $errorMessages = [];

        foreach (request()->file('files') as $file) {
            $lead = $this->processFile($file);

            if (
                isset($lead['status'])
                && $lead['status'] === 'error'
            ) {
                $errorMessages[] = $lead['message'];
            } else {
                $leadData[] = $lead;
            }
        }

        if (isset($errorMessages[0]['code'])) {
            return response()->json(MagicAI::errorHandler($errorMessages[0]['message']));
        }

        if (
            empty($leadData)
            && ! empty($errorMessages)
        ) {
            return response()->json(MagicAI::errorHandler(implode(', ', $errorMessages)), 400);
        }

        if (empty($leadData)) {
            return response()->json(MagicAI::errorHandler(trans('admin::app.leads.no-valid-files')), 400);
        }

        return response()->json([
            'message' => trans('admin::app.leads.create-success'),
            'leads' => $this->createLeads($leadData),
        ]);
    }

    /**
     * Process file.
     *
     * @param  mixed  $file
     */
    private function processFile($file)
    {
        $validator = Validator::make(
            ['file' => $file],
            ['file' => 'required|extensions:'.str_replace(' ', '', self::SUPPORTED_TYPES)]
        );

        if ($validator->fails()) {
            return MagicAI::errorHandler($validator->errors()->first());
        }

        $base64Pdf = base64_encode(file_get_contents($file->getRealPath()));

        $extractedData = MagicAIService::extractDataFromFile($base64Pdf);

        $lead = MagicAI::mapAIDataToLead($extractedData);

        return $lead;
    }

    /**
     * Create multiple leads.
     */
    private function createLeads($rawLeads): array
    {
        $leads = [];

        foreach ($rawLeads as $rawLead) {
            Event::dispatch('lead.create.before');

            foreach ($rawLead['person']['emails'] as $email) {
                $person = $this->personRepository
                    ->whereJsonContains('emails', [['value' => $email['value']]])
                    ->first();

                if ($person) {
                    $rawLead['person']['id'] = $person->id;

                    break;
                }
            }

            $pipeline = $this->pipelineRepository->getDefaultPipeline();

            $stage = $pipeline->stages()->first();

            $lead = $this->leadRepository->create(array_merge($rawLead, [
                'lead_pipeline_id' => $pipeline->id,
                'lead_pipeline_stage_id' => $stage->id,
            ]));

            Event::dispatch('lead.create.after', $lead);

            $leads[] = $lead;
        }

        return $leads;
    }
}
