<?php

namespace App\Http\Controllers;

use App\Services\PublicAgenda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicAgendaController extends Controller
{
    public function __invoke(Request $request, PublicAgenda $agenda): JsonResponse
    {
        $input = $request->validate(['month'=>'sometimes|required|string|date_format:Y-m']);
        return response()->json($agenda->snapshot($input['month'] ?? null))
            ->header('Cache-Control', 'private, no-store');
    }
}
