<?php

use App\Http\Controllers\PublicAgendaController;
use App\Http\Middleware\MaskPublicScan;
use Illuminate\Support\Facades\Route;

// Include at web root after both public POST routes, including when caching routes.
Route::get('/scan-presensi/agenda', PublicAgendaController::class)
    ->middleware('throttle:30,1')->name('public.scanner.agenda');

foreach (['qr/scan', 'face-presensi/scan'] as $uri) {
    Route::getRoutes()->get('POST')[$uri]->middleware(MaskPublicScan::class);
}
