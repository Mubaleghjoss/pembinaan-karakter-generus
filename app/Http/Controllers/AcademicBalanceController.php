<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\KbmController;
use App\Models\User;
use App\Services\AcademicBalance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AcademicBalanceController extends KbmController
{
    public function index(Request $request, string $id, AcademicBalance $balance)
    {
        return $this->handleBalance($request, $id, $balance, false);
    }

    public function apply(Request $request, string $id, AcademicBalance $balance)
    {
        return $this->handleBalance($request, $id, $balance, true);
    }

    private function handleBalance(Request $request, string $id, AcademicBalance $balance, bool $save)
    {
        $user = $request->user('web');
        abort_if(auth('ortu')->check() || auth('siswa')->check(), 403);
        abort_unless($user instanceof User && $this->staffRole($user) === 'admin', 403);
        abort_unless(Str::isUuid($id), 404);
        $allowed = $save ? ['_token', 'month', 'simulation', 'confirm'] : ['month'];
        abort_if(array_diff(array_keys($request->all()), $allowed) !== [], 422);
        $month = $request->input('month');
        if ($month === '') {
            $month = null;
        }
        abort_if($month !== null && !is_string($month), 422);
        try {
            $result = DB::transaction(function () use ($id, $user, $month, $save, $request, $balance) {
                $query = DB::table('kbm_plans')->where('created_by', $user->id)->where('id', $id)
                    ->whereNull('settings->period->from');
                $plan = ($save ? $query->lockForUpdate() : $query)->first();
                abort_unless($plan, 404);
                abort_if($plan->published_at, 409, 'Draf sudah terbit.');
                $data = $balance->simulate($plan, $month, $save);
                if (!$save) {
                    return $data['summary'];
                }
                abort_unless($request->input('confirm') === '1' && is_string($request->input('simulation')), 422);
                abort_unless($data['summary']['changed'] && hash_equals($data['summary']['token'], $request->input('simulation')),
                    409, 'Simulasi berubah atau tidak ada perubahan. Muat ulang matriks.');
                $new = (string) Str::uuid();
                DB::table('kbm_plans')->insert([
                    'id' => $new, 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
                    'settings' => json_encode($data['settings'], JSON_THROW_ON_ERROR),
                    'snapshot' => json_encode($data['snapshot'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
                return $new;
            }, 3);
            $response = $save ? redirect(route('staff.kbm.review', $result).'#plotting')
                ->with('success', 'Pemerataan tersimpan sebagai draf baru. Jadwal belum diterbitkan.')
                : response()->view('academic.balance', $result);
        } catch (ValidationException|HttpExceptionInterface $e) {
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() !== 409) {
                throw $e;
            }
            $response = response()->view('academic.balance', ['id' => $id, 'problem' => $e instanceof ValidationException
                ? $e->validator->errors()->first() : $e->getMessage()], 409);
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
