<?php

use App\Http\Controllers\DeskPeopleController;
use Illuminate\Support\Facades\Route;

// Included in admin/kerja (desk.), auth + admin.only.
Route::controller(DeskPeopleController::class)->group(function () {
    Route::get('people', 'index')->name('people');
    Route::post('people/generus', 'store')->middleware('throttle:20,1,desk-create:')->name('people.store');
    Route::patch('people/{type}/{id}', 'update')->whereNumber('id')->name('people.update');
    Route::put('people/{type}/{id}/password', 'password')->whereNumber('id')
        ->middleware('throttle:6,1,desk-password:')->name('people.password');
});
