<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MaskPublicScan
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Preserve the contract for older unscoped clients, not public event requests.
        if (!$request->hasAny(['event_source', 'event_id', 'event_version'])
            && $request->header('X-Public-Scanner') !== '1') {
            return $response;
        }

        $data = $response instanceof JsonResponse ? $response->getData(true) : [];
        $ok = $response->isSuccessful() && ($data['success'] ?? false) === true;
        $safe = ['success'=>$ok, 'message'=>$ok ? 'Presensi berhasil dicatat.' : 'Presensi tidak dapat diproses.'];
        foreach (['student', 'pamong'] as $kind) {
            if (!$ok || !isset($data[$kind])) {
                continue;
            }
            $row = $data[$kind];
            $initial = mb_substr(trim($row['nama'] ?? ''), 0, 1);
            $safe[$kind] = [
                'nama'=>(preg_match('/^\pL$/u', $initial) ? $initial : '').'***',
                'status'=>in_array($row['status'] ?? null, ['hadir','terlambat','checkout'], true) ? $row['status'] : null,
                'jam'=>preg_match('/^\d{2}:\d{2}$/D', $row['jam'] ?? '') ? $row['jam'] : null,
                'method'=>$request->is('qr/scan') ? 'qr' : 'face',
            ];
        }

        return response()->json($safe, $response->getStatusCode())->header('Cache-Control', 'private, no-store');
    }
}
