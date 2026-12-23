<?php

use App\Http\Controllers\DeskReportsController;
use Illuminate\Support\Facades\Route;

// Included inside admin/kerja (desk.), auth:web + admin.only.
Route::get('laporan', DeskReportsController::class)->name('reports');
