<?php

use App\Http\Controllers\DeskCalendarController;
use Illuminate\Support\Facades\Route;

// Included in the web, auth:web, admin.only group under admin/kerja and desk.
Route::controller(DeskCalendarController::class)->prefix('kalender')->group(function () {
    Route::get('/', 'index')->name('calendar');
    Route::post('kegiatan', 'createActivity')->name('calendar.create');
    Route::put('kegiatan/{id}', 'updateActivity')->whereUuid('id')->name('calendar.update');
    Route::post('rencana', 'generateMonth')->middleware('throttle:12,1')->name('calendar.generate');
    Route::post('terbit/{id}', 'publishMonth')->whereUuid('id')->middleware('throttle:10,1')->name('calendar.publish');
    Route::post('pengganti', 'replaceTeacher')->middleware('throttle:20,1')->name('calendar.replace');
    Route::post('revisi', 'revise')->middleware('throttle:20,1')->name('calendar.revise');
});
