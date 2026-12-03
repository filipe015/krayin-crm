<?php

use Illuminate\Support\Facades\Route;
use Webkul\WhatsApp\Http\Controllers\AdConnectionController;
use Webkul\WhatsApp\Http\Controllers\AdsController;

Route::get('/', [AdsController::class, 'index'])->name('admin.ads.index');
Route::get('data', [AdsController::class, 'data'])->name('admin.ads.data');
Route::get('overview', [AdsController::class, 'overview'])->name('admin.ads.overview');
Route::put('settings', [AdsController::class, 'saveSettings'])->name('admin.ads.settings');

Route::prefix('connections')->controller(AdConnectionController::class)->group(function () {
    Route::get('/', 'index')->name('admin.ads.connections.index');
    Route::get('list', 'list')->name('admin.ads.connections.list');
    Route::post('/', 'store')->middleware('throttle:10,1')->name('admin.ads.connections.store');
    Route::post('facebook', 'facebook')->middleware('throttle:10,1')->name('admin.ads.connections.facebook');
    Route::post('facebook/accounts', 'choose')->name('admin.ads.connections.choose');
    Route::put('{connection}', 'update')->name('admin.ads.connections.update');
    Route::post('{connection}/sync', 'sync')->name('admin.ads.connections.sync');
    Route::delete('{connection}', 'destroy')->name('admin.ads.connections.destroy');
});
