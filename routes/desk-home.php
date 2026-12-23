<?php

use App\Http\Controllers\DeskSearchController;
use Illuminate\Support\Facades\Route;

// Included inside the authenticated admin/kerja (desk.) group.
Route::get('search', DeskSearchController::class)->middleware('throttle:60,1')->name('search');
