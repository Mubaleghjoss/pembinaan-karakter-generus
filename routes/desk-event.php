<?php

use App\Http\Controllers\DeskEventController;
use Illuminate\Support\Facades\Route;

// Include at web top level, outside the administrator group.
Route::middleware('auth:web')->prefix('petugas/presensi')->controller(DeskEventController::class)->group(function () {
    Route::get('/', 'index')->name('desk.events');
    Route::get('acara', 'show')->name('desk.event');
    Route::get('rekap', 'monitor')->middleware('throttle:60,1')->name('desk.event.monitor');
    Route::get('ekspor/{format}', 'export')->whereIn('format', ['pdf','xlsx'])->middleware('throttle:10,1')->name('desk.event.export');
    Route::post('catat/{method}', 'capture')->whereIn('method', ['manual','qr','face'])->middleware('throttle:90,1')->name('desk.event.capture');
    Route::post('waktu/{action}', 'window')->whereIn('action', ['close','reopen'])->middleware('throttle:20,1')->name('desk.event.window');
});
