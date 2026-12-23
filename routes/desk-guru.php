<?php

use App\Http\Controllers\DeskGuruController;
use Illuminate\Support\Facades\Route;

// Included inside admin/kerja (desk.), auth + admin.only.
Route::get('guru/create', [DeskGuruController::class, 'create'])->name('guru.create');
Route::post('guru', [DeskGuruController::class, 'store'])->middleware('throttle:10,1,desk-guru:')->name('guru.store');
