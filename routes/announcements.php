<?php

use App\Http\Controllers\AnnouncementController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/announcements')->controller(AnnouncementController::class)->group(function () {
    Route::get('/', 'manage')->name('index');
    Route::post('/', 'save')->name('store');
    Route::post('/preview', 'preview')->name('preview');
    Route::get('/{id}', 'manage')->whereNumber('id')->name('show');
    Route::post('/{id}', 'save')->whereNumber('id')->name('update');
    Route::post('/{id}/publish', 'publish')->whereNumber('id')->name('publish');
    Route::get('/{id}/stats', 'stats')->whereNumber('id')->name('stats');
    Route::get('/{id}/files/{kind}', 'adminFile')->whereNumber('id')->whereIn('kind', ['image', 'pdf'])->name('file');
});
