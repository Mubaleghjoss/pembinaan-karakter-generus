<?php

use App\Http\Controllers\DeskAttendanceController;
use Illuminate\Support\Facades\Route;

// Included inside admin/kerja (desk.), web, auth:web and admin.only.
Route::controller(DeskAttendanceController::class)->prefix('presensi')->group(function () {
    Route::get('/', 'index')->name('attendance');
    Route::post('aturan', 'save')->middleware('throttle:30,1')->name('attendance.save');
    Route::post('catat/{method}', 'capture')->whereIn('method', ['manual', 'qr', 'face'])
        ->middleware('throttle:90,1')->name('attendance.capture');
});
