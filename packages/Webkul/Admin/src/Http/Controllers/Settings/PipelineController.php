<?php

namespace Webkul\Admin\Http\Controllers\Settings;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Event;
use Illuminate\View\View;
use Webkul\Admin\DataGrids\Settings\PipelineDataGrid;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Http\Requests\PipelineForm;
use Webkul\Lead\Models\Pipeline;
use Webkul\Lead\Services\PipelineSwitches;
use Webkul\Lead\Repositories\PipelineRepository;

class PipelineController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(protected PipelineRepository $pipelineRepository) {}

    /**
     * Display a listing of the resource.
     */
    public function index(): View|JsonResponse
    {
        if (request()->ajax()) {
            return datagrid(PipelineDataGrid::class)->process();
        }

        return view('admin::settings.pipelines.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): View
    {
        return view('admin::settings.pipelines.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PipelineForm $request): RedirectResponse
    {
        $request->validated();

        $request->merge([
            'is_default' => request()->has('is_default') ? 1 : 0,
            'type' => in_array(request('type'), Pipeline::TYPES, true) ? request('type') : 'commercial',
            'counts_in_reports' => request()->boolean('counts_in_reports', true) ? 1 : 0,
            'stages' => $this->withFixedStageCodes((array) request('stages', [])),
        ]);

        Event::dispatch('settings.pipeline.create.before');

        $pipeline = $this->pipelineRepository->create($request->all());

        $this->saveSwitches($pipeline->id);

        Event::dispatch('settings.pipeline.create.after', $pipeline);

        session()->flash('success', trans('admin::app.settings.pipelines.index.create-success'));

        return redirect()->route('admin.settings.pipelines.index');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(int $id): View
    {
        $pipeline = $this->pipelineRepository->findOrFail($id);

        return view('admin::settings.pipelines.edit', compact('pipeline'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(PipelineForm $request, int $id): RedirectResponse
    {
        $request->validated();

        $isDefault = request()->has('is_default') ? 1 : 0;

        if (! $isDefault) {
            $defaultCount = $this->pipelineRepository->findWhere(['is_default' => 1])->count();

            $pipeline = $this->pipelineRepository->find($id);

            if (
                $defaultCount === 1
                && $pipeline->is_default
            ) {
                session()->flash('error', trans('admin::app.settings.pipelines.index.default-required'));

                return redirect()->back();
            }
        }

        $request->merge([
            'is_default' => $isDefault,
            'type' => in_array(request('type'), Pipeline::TYPES, true) ? request('type') : 'commercial',
            'counts_in_reports' => request()->boolean('counts_in_reports', true) ? 1 : 0,
        ]);

        Event::dispatch('settings.pipeline.update.before', $id);

        $pipeline = $this->pipelineRepository->update($request->all(), $id);

        $this->saveSwitches($pipeline->id);

        Event::dispatch('settings.pipeline.update.after', $pipeline);

        session()->flash('success', trans('admin::app.settings.pipelines.index.update-success'));

        return redirect()->route('admin.settings.pipelines.index');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id): JsonResponse
    {
        $pipeline = $this->pipelineRepository->findOrFail($id);

        if ($pipeline->is_default) {
            return response()->json([
                'message' => trans('admin::app.settings.pipelines.index.default-delete-error'),
            ], 400);
        } else {
            $defaultPipeline = $this->pipelineRepository->getDefaultPipeline();

            $pipeline->leads()->update([
                'lead_pipeline_id' => $defaultPipeline->id,
                'lead_pipeline_stage_id' => $defaultPipeline->stages()->first()->id,
            ]);
        }

        try {
            Event::dispatch('settings.pipeline.delete.before', $id);

            $this->pipelineRepository->delete($id);

            PipelineSwitches::forget((int) $id);

            Event::dispatch('settings.pipeline.delete.after', $id);

            return response()->json([
                'message' => trans('admin::app.settings.pipelines.index.delete-success'),
            ], 200);
        } catch (\Exception $exception) {
            return response()->json([
                'message' => trans('admin::app.settings.pipelines.index.delete-failed'),
            ], 400);
        }

        return response()->json([
            'message' => trans('admin::app.settings.pipelines.index.delete-failed'),
        ], 400);
    }

    /**
     * The per-pipeline switches of the form ("Avisar a equipe de novas mensagens"). A switch
     * left out of the request (old API clients) keeps what was there, or the default by type.
     */
    private function saveSwitches(int $pipelineId): void
    {
        foreach (PipelineSwitches::SWITCHES as $switch) {
            if (request()->has($switch)) {
                PipelineSwitches::set($pipelineId, $switch, request()->boolean($switch));
            }
        }
    }

    /**
     * The create form always sends the first, won and lost stages under these keys. The rest of the
     * CRM (closing date, reports, goals, funnel rules, lost reasons) finds them by code, so their codes
     * stay new, won and lost whatever the stages are called (renaming "Ganho" once made it "ganho").
     */
    private function withFixedStageCodes(array $stages): array
    {
        foreach (['stage_1' => 'new', 'stage_99' => 'won', 'stage_100' => 'lost'] as $key => $code) {
            if (isset($stages[$key]) && is_array($stages[$key])) {
                $stages[$key]['code'] = $code;
            }
        }

        return $stages;
    }
}
