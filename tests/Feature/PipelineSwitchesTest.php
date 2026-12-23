<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Webkul\Lead\Models\Pipeline;
use Webkul\Lead\Services\PipelineSwitches;

uses(DatabaseTransactions::class);

function zzSwitchStages(): array
{
    return [
        'stage_1' => ['name' => 'Novo', 'code' => 'new', 'probability' => 100, 'sort_order' => 1],
        'stage_99' => ['name' => 'Ganho', 'code' => 'won', 'probability' => 100, 'sort_order' => 2],
        'stage_100' => ['name' => 'Perdido', 'code' => 'lost', 'probability' => 0, 'sort_order' => 3],
    ];
}

it('turns the new message notice on for commercial pipelines and off for the others by default', function () {
    $make = fn (string $type) => DB::table('lead_pipelines')->insertGetId(['name' => 'ZZ chave '.uniqid(), 'type' => $type, 'counts_in_reports' => 1, 'rotten_days' => 30, 'is_default' => 0, 'created_at' => now(), 'updated_at' => now()]);

    expect(PipelineSwitches::get($make('commercial'), PipelineSwitches::NOTIFY_NEW_MESSAGES))->toBeTrue()
        ->and(PipelineSwitches::get($make('post_sale'), PipelineSwitches::NOTIFY_NEW_MESSAGES))->toBeFalse()
        ->and(PipelineSwitches::get($make('other'), PipelineSwitches::NOTIFY_NEW_MESSAGES))->toBeFalse();
});

it('saves the switch from the pipeline form, shows it when editing and forgets it with the pipeline', function () {
    $admin = getDefaultAdmin();

    test()->actingAs($admin, 'user')->post(route('admin.settings.pipelines.store'), ['name' => 'ZZ pós-viagem '.uniqid(), 'rotten_days' => 30, 'type' => 'post_sale', 'counts_in_reports' => 0, 'notify_new_messages' => 1, 'stages' => zzSwitchStages()])->assertRedirect();

    $pipeline = Pipeline::query()->where('name', 'like', 'ZZ pós-viagem%')->latest('id')->first();

    expect(PipelineSwitches::get($pipeline->id, PipelineSwitches::NOTIFY_NEW_MESSAGES))->toBeTrue();

    $html = test()->actingAs($admin, 'user')->get(route('admin.settings.pipelines.edit', ['id' => $pipeline->id]))->assertOk()->getContent();
    expect($html)->toContain('name="notify_new_messages"');

    $stages = DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipeline->id)->get()
        ->mapWithKeys(fn ($stage) => [$stage->id => ['name' => $stage->name, 'code' => $stage->code, 'probability' => $stage->probability, 'sort_order' => $stage->sort_order]])->all();

    test()->actingAs($admin, 'user')->post(route('admin.settings.pipelines.update', ['id' => $pipeline->id]), ['name' => $pipeline->name, 'rotten_days' => 30, 'type' => 'post_sale', 'counts_in_reports' => 0, 'notify_new_messages' => 0, 'stages' => $stages])->assertRedirect();

    expect(PipelineSwitches::get($pipeline->id, PipelineSwitches::NOTIFY_NEW_MESSAGES))->toBeFalse();

    test()->actingAs($admin, 'user')->delete(route('admin.settings.pipelines.delete', ['id' => $pipeline->id]));

    expect(DB::table('core_config')->where('code', 'like', 'pipeline.'.$pipeline->id.'.%')->count())->toBe(0);
});

it('leaves the switch alone when the form does not send it', function () {
    $pipelineId = DB::table('lead_pipelines')->insertGetId(['name' => 'ZZ api '.uniqid(), 'type' => 'post_sale', 'counts_in_reports' => 0, 'rotten_days' => 30, 'is_default' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $stageId = DB::table('lead_pipeline_stages')->insertGetId(['name' => 'Novo', 'code' => 'new', 'probability' => 100, 'sort_order' => 1, 'lead_pipeline_id' => $pipelineId]);
    PipelineSwitches::set($pipelineId, PipelineSwitches::NOTIFY_NEW_MESSAGES, true);

    test()->actingAs(getDefaultAdmin(), 'user')->post(route('admin.settings.pipelines.update', ['id' => $pipelineId]), ['name' => 'ZZ api editado '.uniqid(), 'rotten_days' => 30, 'type' => 'post_sale', 'counts_in_reports' => 0, 'stages' => [$stageId => ['name' => 'Novo', 'code' => 'new', 'probability' => 100, 'sort_order' => 1]]])->assertRedirect();

    expect(PipelineSwitches::get($pipelineId, PipelineSwitches::NOTIFY_NEW_MESSAGES))->toBeTrue();
});
