<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AwardsChecklistPoints;
use App\Http\Controllers\Controller;
use App\Models\PamongActivityLog;
use App\Models\SiswaKarakterChecklist;
use App\Models\User;
use App\Services\KelompokBinaanReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * API v1 — verifikasi tugas PKG oleh pamong.
 *
 * Hanya admin aktif atau pamong utama kelompok binaan aktif.
 *
 * Poin diberikan lewat trait AwardsChecklistPoints supaya identik dengan web.
 */
class PamongVerifikasiController extends Controller
{
    use AwardsChecklistPoints;

    /**
     * Daftar checklist untuk diverifikasi.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->staffFromToken($request);
        if (! $user instanceof User) {
            return $this->forbiddenNonStaff();
        }

        $perPage = min(max((int) $request->get('per_page', 20), 1), 50);
        $status = (string) $request->get('status', 'unverified');

        $query = SiswaKarakterChecklist::query()
            ->with(['siswa:id,nama,nis,kelas_id', 'siswa.kelas:id,nama', 'karakter', 'verifier:id,name'])
            ->orderByDesc('checked_at')->orderByDesc('id');

        KelompokBinaanReview::scope($query, $user);

        if ($status === 'verified') {
            $query->verified();
        } elseif ($status === 'unverified') {
            $query->unverified();
        }

        if ($siswaId = $request->get('siswa_id')) {
            $query->where('siswa_id', (int) $siswaId);
        }

        if ($karakterId = $request->get('karakter_id')) {
            $query->where('karakter_id', (int) $karakterId);
        }

        if ($dateFrom = $request->get('date_from')) {
            $query->whereDate('checked_at', '>=', $dateFrom);
        }

        if ($dateTo = $request->get('date_to')) {
            $query->whereDate('checked_at', '<=', $dateTo);
        }

        $page = $query->paginate($perPage);

        $statsQuery = KelompokBinaanReview::scope(SiswaKarakterChecklist::query(), $user);
        $stats = $statsQuery
            ->selectRaw('SUM(CASE WHEN verified_at IS NOT NULL THEN 1 ELSE 0 END) as verified')
            ->selectRaw('SUM(CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END) as unverified')
            ->first();

        return response()->json([
            'success' => true,
            'data' => collect($page->items())
                ->map(fn (SiswaKarakterChecklist $c) => $this->payload($c))
                ->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'status' => $status,
                'terverifikasi' => (int) ($stats->verified ?? 0),
                'menunggu' => (int) ($stats->unverified ?? 0),
                'scope' => $user->isTeacher() ? 'assigned' : 'all',
            ],
        ]);
    }

    /**
     * Verifikasi satu checklist + pemberian poin.
     */
    public function verify(Request $request, SiswaKarakterChecklist $checklist): JsonResponse
    {
        $user = $this->staffFromToken($request);
        if (! $user instanceof User) {
            return $this->forbiddenNonStaff();
        }

        $data = $request->validate([
            'notes' => 'nullable|string|max:500',
        ]);

        [$code, $checklist, $poin] = $this->transition($user, $checklist->id, $data['notes'] ?? null);
        if ($code === 'ALREADY_VERIFIED') {
            return response()->json([
                'success' => false,
                'error' => 'Conflict',
                'message' => 'Tugas ini sudah diverifikasi',
                'code' => 'ALREADY_VERIFIED',
                'data' => $this->payload($checklist),
            ], 409);
        }

        if ($code !== null) {
            return $this->transitionError($code);
        }

        $this->logActivity(
            $user,
            $request,
            'Memverifikasi tugas PKG (mobile): '.($checklist->karakter->nama ?? 'karakter')
                .' untuk siswa '.($checklist->siswa->nama ?? ''),
            ['checklist_id' => $checklist->id, 'siswa_id' => $checklist->siswa_id]
        );

        return response()->json([
            'success' => true,
            'message' => 'Tugas berhasil diverifikasi. +'.$poin.' poin diberikan.',
            'data' => $this->payload($checklist),
            'meta' => ['poin_diberikan' => $poin],
        ]);
    }

    /**
     * Batalkan verifikasi (poin ditarik kembali).
     *
     * Endpoint ini tidak menghapus berkas bukti.
     */
    public function unverify(Request $request, SiswaKarakterChecklist $checklist): JsonResponse
    {
        $user = $this->staffFromToken($request);
        if (! $user instanceof User) {
            return $this->forbiddenNonStaff();
        }

        $data = $request->validate([
            'reason' => 'required|string|min:5|max:500',
        ]);

        [$code, $checklist, $poin] = $this->transition($user, $checklist->id, null, $data['reason']);
        if ($code === 'NOT_VERIFIED') {
            return response()->json([
                'success' => false,
                'error' => 'Conflict',
                'message' => 'Tugas ini belum diverifikasi',
                'code' => 'NOT_VERIFIED',
            ], 409);
        }

        if ($code !== null) {
            return $this->transitionError($code);
        }

        $this->logActivity(
            $user,
            $request,
            'Membatalkan verifikasi tugas PKG (mobile): '
                .($checklist->karakter->nama ?? 'karakter').'. Alasan: '.$data['reason'],
            ['checklist_id' => $checklist->id, 'reason' => $data['reason']]
        );

        return response()->json([
            'success' => true,
            'message' => 'Verifikasi dibatalkan. '.$poin.' poin ditarik kembali. '
                .'Berkas bukti tetap disimpan.',
            'data' => $this->payload($checklist),
            'meta' => ['poin_ditarik' => $poin],
        ]);
    }

    /**
     * Verifikasi beberapa checklist sekaligus.
     *
     * Fail-closed: id yang di luar wewenang atau sudah terverifikasi
     * dilaporkan per item, bukan membatalkan seluruh permintaan.
     */
    public function bulkVerify(Request $request): JsonResponse
    {
        $user = $this->staffFromToken($request);
        if (! $user instanceof User) {
            return $this->forbiddenNonStaff();
        }

        $data = $request->validate([
            'ids' => 'required|array|min:1|max:50',
            'ids.*' => 'integer|min:1',
            'notes' => 'nullable|string|max:500',
        ]);

        $berhasil = [];
        $gagal = [];
        $totalPoin = 0;

        foreach (array_unique(array_map('intval', $data['ids'])) as $id) {
            [$code, , $poin] = $this->transition($user, $id, $data['notes'] ?? null);
            if ($code !== null) {
                $gagal[] = ['id' => $id, 'alasan' => match ($code) {
                    'ALREADY_VERIFIED' => 'Sudah diverifikasi',
                    default => 'Data tidak ditemukan atau di luar binaan Anda',
                }];

                continue;
            }

            $totalPoin += $poin;
            $berhasil[] = ['id' => $id, 'poin' => $poin];
        }

        if ($berhasil !== []) {
            $this->logActivity(
                $user,
                $request,
                'Verifikasi massal tugas PKG (mobile): '.count($berhasil).' checklist',
                ['ids' => array_column($berhasil, 'id')]
            );
        }

        return response()->json([
            'success' => true,
            'message' => count($berhasil).' tugas diverifikasi, '.count($gagal).' dilewati.',
            'data' => ['berhasil' => $berhasil, 'gagal' => $gagal],
            'meta' => ['total_poin' => $totalPoin],
        ]);
    }

    /**
     * Token staff (model User) atau null bila token milik siswa/ortu.
     */
    private function staffFromToken(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User && KelompokBinaanReview::allows($user) ? $user : null;
    }

    private function transition(User $user, int $id, ?string $notes, ?string $reason = null): array
    {
        $studentId = SiswaKarakterChecklist::query()->whereKey($id)->value('siswa_id');
        if ($studentId === null) {
            return ['NOT_FOUND', null, 0];
        }

        return DB::transaction(function () use ($user, $id, $studentId, $notes, $reason) {
            if (! KelompokBinaanReview::lockStudentAndCheck($user, $studentId)) {
                return ['SISWA_NOT_ASSIGNED', null, 0];
            }

            $checklist = SiswaKarakterChecklist::query()->where('siswa_id', $studentId)->lockForUpdate()->find($id);
            if (! $checklist) {
                return ['NOT_FOUND', null, 0];
            }
            $checklist->load(['siswa.kelas', 'karakter', 'verifier']);

            if ($reason === null) {
                if ($checklist->verified_at !== null) {
                    return ['ALREADY_VERIFIED', $checklist, 0];
                }
                $checklist->update(['verified_by' => $user->id, 'verified_at' => now(), 'notes' => $notes]);
                $checklist->setRelation('verifier', $user);
                $points = $this->awardVerificationPoints($checklist);
            } else {
                if ($checklist->verified_at === null) {
                    return ['NOT_VERIFIED', $checklist, 0];
                }
                if (! KelompokBinaanReview::canUndo($user, $checklist)) {
                    return ['HISTORICAL_VERIFICATION', null, 0];
                }
                $points = $this->reverseVerificationPoints($checklist, $reason, $user->username ?? $user->name ?? 'Pamong');
                $checklist->update(['verified_by' => null, 'verified_at' => null, 'notes' => null]);
                $checklist->setRelation('verifier', null);
            }

            return [null, $checklist, $points];
        }, 3);
    }

    private function transitionError(string $code): JsonResponse
    {
        return match ($code) {
            'NOT_FOUND' => response()->json(['success' => false, 'message' => 'Tugas tidak ditemukan', 'code' => $code], 404),
            'HISTORICAL_VERIFICATION' => response()->json(['success' => false, 'message' => 'Hanya admin atau pamong yang memverifikasi tugas ini yang dapat membatalkannya', 'code' => $code], 403),
            default => $this->forbiddenNotAssigned(),
        };
    }

    private function logActivity(User $user, Request $request, string $description, array $metadata): void
    {
        if (! $user->usesPamongPermissionSystem()) {
            return;
        }

        PamongActivityLog::log(
            userId: $user->id,
            action: 'verify',
            description: $description,
            module: 'tracer_karakter',
            metadata: $metadata,
            ipAddress: $request->ip()
        );
    }

    private function forbiddenNonStaff(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'Forbidden',
            'message' => 'Endpoint ini hanya untuk akun pamong/admin',
            'code' => 'NOT_STAFF_TOKEN',
        ], 403);
    }

    private function forbiddenNotAssigned(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'Forbidden',
            'message' => 'Siswa ini bukan binaan Anda',
            'code' => 'SISWA_NOT_ASSIGNED',
        ], 403);
    }

    private function payload(SiswaKarakterChecklist $c): array
    {
        return [
            'id' => $c->id,
            'siswa_id' => $c->siswa_id,
            'siswa_nama' => $c->siswa?->nama,
            'siswa_nis' => $c->siswa?->nis,
            'kelas' => $c->siswa?->kelas?->nama,
            'karakter_id' => $c->karakter_id,
            'karakter_nama' => $c->karakter?->nama,
            'kategori' => $c->karakter?->kategori,
            'poin' => $c->karakter?->poin,
            'checked_at' => $c->checked_at?->toIso8601String(),
            'hasil_teks' => $c->hasil_teks,
            'student_note' => $c->student_note,
            'is_verified' => $c->verified_at !== null,
            'verified_at' => $c->verified_at?->toIso8601String(),
            'verified_by' => $c->verifier?->name,
            'notes' => $c->notes,
            'has_proof_photo' => filled($c->proof_path),
            'has_proof_voice' => filled($c->voice_note_path),
            'proof_requirement' => $c->karakter?->proof_requirement ?? 'optional',
        ];
    }
}
