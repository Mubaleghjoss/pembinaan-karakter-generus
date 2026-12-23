<?php

use App\Http\Controllers\GuruOnboardingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:web', 'guru.profile', 'guru.password'])->group(function () {
    Route::get('guru/lengkapi', [GuruOnboardingController::class, 'show'])->name('guru.onboard');
    Route::post('guru/lengkapi', [GuruOnboardingController::class, 'store'])
        ->middleware('throttle:8,1,guru-onboard:')->name('guru.onboard.store');
});
