<?php

use Illuminate\Support\Facades\Route;
use Webkul\WhatsApp\Http\Controllers\CampaignController;
use Webkul\WhatsApp\Http\Controllers\OptOutController;

Route::get('/', [CampaignController::class, 'index'])->name('admin.whatsapp.campaigns.index');
Route::get('list', [CampaignController::class, 'list'])->name('admin.whatsapp.campaigns.list');
Route::get('create', [CampaignController::class, 'create'])->name('admin.whatsapp.campaigns.create');
Route::get('templates', [CampaignController::class, 'templates'])->name('admin.whatsapp.campaigns.templates');
Route::post('/', [CampaignController::class, 'store'])->name('admin.whatsapp.campaigns.store');

Route::get('optouts', [OptOutController::class, 'index'])->name('admin.whatsapp.campaigns.optouts.index');
Route::get('optouts/list', [OptOutController::class, 'list'])->name('admin.whatsapp.campaigns.optouts.list');
Route::post('optouts', [OptOutController::class, 'store'])->name('admin.whatsapp.campaigns.optouts.store');
Route::delete('optouts/{id}', [OptOutController::class, 'destroy'])->whereNumber('id')->name('admin.whatsapp.campaigns.optouts.delete');

Route::whereNumber('id')->group(function () {
    Route::get('{id}', [CampaignController::class, 'show'])->name('admin.whatsapp.campaigns.show');
    Route::get('{id}/data', [CampaignController::class, 'data'])->name('admin.whatsapp.campaigns.data');
    Route::get('{id}/recipients', [CampaignController::class, 'recipients'])->name('admin.whatsapp.campaigns.recipients');
    Route::get('{id}/edit', [CampaignController::class, 'edit'])->name('admin.whatsapp.campaigns.edit');
    Route::put('{id}', [CampaignController::class, 'update'])->name('admin.whatsapp.campaigns.update');
    Route::delete('{id}', [CampaignController::class, 'destroy'])->name('admin.whatsapp.campaigns.delete');
    Route::post('{id}/audience', [CampaignController::class, 'audience'])->name('admin.whatsapp.campaigns.audience');
    Route::post('{id}/recipients/{recipientId}/remove', [CampaignController::class, 'removeRecipient'])->whereNumber('recipientId')->name('admin.whatsapp.campaigns.recipients.remove');
    Route::post('{id}/recipients/{recipientId}/restore', [CampaignController::class, 'restoreRecipient'])->whereNumber('recipientId')->name('admin.whatsapp.campaigns.recipients.restore');
    Route::post('{id}/start', [CampaignController::class, 'start'])->name('admin.whatsapp.campaigns.start');
    Route::post('{id}/pause', [CampaignController::class, 'pause'])->name('admin.whatsapp.campaigns.pause');
    Route::post('{id}/resume', [CampaignController::class, 'resume'])->name('admin.whatsapp.campaigns.resume');
    Route::post('{id}/cancel', [CampaignController::class, 'cancel'])->name('admin.whatsapp.campaigns.cancel');
});
