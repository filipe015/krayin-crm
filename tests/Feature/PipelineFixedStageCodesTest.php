<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Webkul\Lead\Models\Pipeline;

uses(DatabaseTransactions::class);

/**
 * The create form used to turn the stage names into codes, so a pipeline made in Portuguese got
 * "novo", "ganho" and "perdido": the CRM then never saw its deals as won or lost.
 */
it('keeps the codes new, won and lost whatever the fixed stages are called', function () {
    $stages = [
        'stage_1' => ['name' => 'Novo', 'code' => 'novo', 'probability' => 100, 'sort_order' => 1],
        'stage_2' => ['name' => 'Em contato', 'code' => 'em-contato', 'probability' => 100, 'sort_order' => 2],
        'stage_99' => ['name' => 'Ganho', 'code' => 'ganho', 'probability' => 100, 'sort_order' => 3],
        'stage_100' => ['name' => 'Perdido', 'code' => 'perdido', 'probability' => 0, 'sort_order' => 4],
    ];

    test()->actingAs(getDefaultAdmin(), 'user')
        ->post(route('admin.settings.pipelines.store'), ['name' => 'ZZ códigos '.uniqid(), 'rotten_days' => 30, 'stages' => $stages])
        ->assertRedirect();

    $pipeline = Pipeline::query()->where('name', 'like', 'ZZ códigos%')->latest('id')->first();

    expect(DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipeline->id)->orderBy('sort_order')->pluck('code', 'name')->all())
        ->toBe(['Novo' => 'new', 'Em contato' => 'em-contato', 'Ganho' => 'won', 'Perdido' => 'lost']);
});

it('sends the fixed codes from the create form instead of the stage names', function () {
    $html = test()->actingAs(getDefaultAdmin(), 'user')->get(route('admin.settings.pipelines.create'))->assertOk()->getContent();

    expect($html)->toContain('isDragable(element) ? slugify(element.name) : element.code');
});
