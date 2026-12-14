<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Karakter;
use App\Models\KarakterLuhur;
use App\Models\Presensi;
use App\Models\Siswa;
use App\Models\SiswaKarakterChecklist;
use App\Support\TugasPkgKarakterLuhurLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class PencapaianPkgController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $siswa = $request->user();
        abort_unless($siswa instanceof Siswa && $siswa->canLogin(), 403);

        $token = $siswa->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && ! $token->can('*')
            && ($token->can('siswa') || $token->can('ortu')), 403);

        // Both login flows issue the token to the same Siswa model. A parent
        // token represents one child, not a family-wide account or selector.
        return response()->json([
            'success' => true,
            'data' => [
                'siswa_id' => $siswa->id,
                'presensi' => $this->presensi($siswa->id),
                'karakter_luhur' => $this->karakterLuhur($siswa->id),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function presensi(int $siswaId): array
    {
        $recorded = array_fill_keys(['hadir', 'terlambat', 'izin', 'sakit', 'alpha', 'lainnya'], 0);
        $verified = $recorded;

        $rows = Presensi::query()->where('siswa_id', $siswaId)
            ->select('status')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN is_verified THEN 1 ELSE 0 END) as verified')
            ->groupBy('status')->get();

        foreach ($rows as $row) {
            $status = array_key_exists($row->status, $recorded) ? $row->status : 'lainnya';
            $recorded[$status] += (int) $row->total;
            $verified[$status] += (int) $row->verified;
        }

        return [
            'label' => 'Presensi tercatat sepanjang waktu',
            'cakupan' => 'seluruh_catatan_presensi',
            'total_tercatat' => array_sum($recorded),
            'status_tercatat' => $recorded,
            'total_terverifikasi' => array_sum($verified),
            'status_terverifikasi' => $verified,
        ];
    }

    private function karakterLuhur(int $siswaId): array
    {
        $catalog = KarakterLuhur::query()
            ->whereBetween('nomor', [TugasPkgKarakterLuhurLink::FIRST_NUMBER, TugasPkgKarakterLuhurLink::LAST_NUMBER])
            ->orderBy('nomor')->orderBy('id')
            ->get(['id', 'nomor', 'slug', 'nama', 'kategori']);
        $ids = $catalog->modelKeys();

        $mappings = Karakter::query()->whereIn('karakter_luhur_id', $ids)
            ->select('karakter_luhur_id')->selectRaw('COUNT(*) as total')
            ->groupBy('karakter_luhur_id')->pluck('total', 'karakter_luhur_id');

        // One submission per task/work day. Prefer verified work over a
        // duplicate pending retry. Both queries exclude soft-deleted rows.
        $daily = SiswaKarakterChecklist::query()->where('siswa_id', $siswaId)
            ->whereNotNull('checked_at')
            ->selectRaw('COALESCE(MIN(CASE WHEN verified_at IS NOT NULL THEN id END), MIN(id))')
            ->groupBy('karakter_id')->groupByRaw('DATE(checked_at)');
        $submissions = SiswaKarakterChecklist::query()
            ->whereIn('id', $daily)->whereIn('karakter_luhur_snapshot_id', $ids)
            ->select('karakter_luhur_snapshot_id')
            ->selectRaw('COUNT(verified_at) as verified, COUNT(*) - COUNT(verified_at) as pending')
            ->groupBy('karakter_luhur_snapshot_id')->get()->keyBy('karakter_luhur_snapshot_id');

        $items = $catalog->map(fn (KarakterLuhur $karakter) => [
            'id' => $karakter->id,
            'nomor' => $karakter->nomor,
            'slug' => $karakter->slug,
            'nama' => $karakter->nama,
            'kategori' => $karakter->kategori,
            'tugas_terpetakan' => (int) ($mappings[$karakter->id] ?? 0),
            'pengajuan_terverifikasi' => (int) ($submissions[$karakter->id]->verified ?? 0),
            'pengajuan_menunggu_verifikasi' => (int) ($submissions[$karakter->id]->pending ?? 0),
        ]);

        return [
            'total_karakter' => $items->count(),
            'karakter_terpetakan' => $items->where('tugas_terpetakan', '>', 0)->count(),
            'karakter_dengan_pengajuan_terverifikasi' => $items->where('pengajuan_terverifikasi', '>', 0)->count(),
            'items' => $items->all(),
        ];
    }
}
