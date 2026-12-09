<?php

use Illuminate\Support\Facades\Route;
use Webkul\WhatsApp\Http\Controllers\AiAgentController;

// Parameters are named so that no model binding (Concord binds "session", "source"...) catches them.
// Every route here is mapped in Config/acl.php: the Bouncer lets an unmapped route through.
Route::controller(AiAgentController::class)->group(function () {
    Route::get('/', 'index')->name('admin.ai-agent.index');

    Route::prefix('{number}')->whereNumber(['number', 'sourceId'])->group(function () {
        Route::get('runs', 'runs')->name('admin.ai-agent.runs');
        Route::put('settings', 'updateSettings')->name('admin.ai-agent.settings.update');
        Route::put('connection', 'updateConnection')->name('admin.ai-agent.connection.update');
        Route::post('connection/test', 'testConnection')->middleware('throttle:10,1,ai-agent-ping')->name('admin.ai-agent.connection.test');
        Route::post('connection/models', 'models')->middleware('throttle:20,1,ai-agent-models')->name('admin.ai-agent.connection.models');
        Route::post('sources', 'storeSource')->name('admin.ai-agent.sources.store');
        Route::put('sources/{sourceId}', 'updateSource')->name('admin.ai-agent.sources.update');
        Route::delete('sources/{sourceId}', 'destroySource')->name('admin.ai-agent.sources.destroy');
        Route::post('test', 'test')->middleware('throttle:20,1,ai-agent-test')->name('admin.ai-agent.test');
    });
});
