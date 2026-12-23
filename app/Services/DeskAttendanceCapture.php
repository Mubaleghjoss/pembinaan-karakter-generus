<?php

namespace App\Services;

use App\Models\FaceProfile;
use App\Models\Presensi;
use App\Models\Siswa;
use App\Services\Contracts\QrTokenServiceInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

final class DeskAttendanceCapture
{
    public function __construct(private DeskAttendance $desk, private QrTokenServiceInterface $qr, private FaceAttendanceService $faces) {}

    private function check(array $session, string $method, string $version): void
    {
        abort_unless($session['version'] === $version && $session['live'], 409, 'Presensi tertutup atau jadwal berubah. Muat ulang halaman.');
        abort_unless(in_array($method, $session['methods'], true), 403);
    }

    public function record(array $input, string $method, int $actor): string
    {
        $resolve = function () use ($input, $method) {
            $session = $this->desk->resolve($input['source'], $input['id']);
            $this->check($session, $method, $input['version']);
            return $session;
        };
        $proof = null;
        try {
            $match = $location = $parts = null;
            if ($method === 'face') {
                // Do not hold source locks during the full-gallery identity search.
                DB::transaction($resolve);
                abort_unless($this->faces->config()['enabled_siswa'], 403);
                $location = $this->faces->validateLocation($input['location']);
                $match = $this->faces->findBestProfileMatch($input['descriptor'], [FaceProfile::SUBJECT_SISWA]);
                abort_unless(($match['accepted'] ?? false) && $match['subject'] instanceof Siswa, 422, 'Wajah tidak cocok.');
                $student = $match['subject']->id;
            } elseif ($method === 'qr') {
                $parts = explode(config('qrcode.payload.delimiter', '|'), $input['qr']);
                abort_unless(count($parts) === 5 && $parts[0] === config('qrcode.payload.prefix', 'PKG')
                    && $parts[1] === (string) config('qrcode.payload.version', '1') && ctype_digit($parts[2]), 422, 'QR tidak valid.');
                $student = $parts[2];
            } else {
                $student = $input['siswa_id'];
            }
            return DB::transaction(function () use ($resolve, $method, $input, $actor, $student, $match, $parts, $location, &$proof) {
                $session = $resolve();
                $rule = $session['rule'];
                $siswa = $this->desk->roster($session)->whereKey($student)->lockForUpdate()->first();
                abort_unless($siswa, 403, 'Bukan peserta aktif.');
                if ($parts) {
                    abort_unless($siswa->qr_secret_salt && $this->qr->verify($siswa, $parts[3])
                        && hash_equals(substr(hash_hmac(config('qrcode.encryption.hmac_algorithm', 'sha256'),
                            $siswa->id.$parts[3], $siswa->qr_secret_salt), 0, 16), $parts[4]), 422, 'QR tidak valid atau kedaluwarsa.');
                }
                $key = ['rule_id'=>$rule->id, 'siswa_id'=>$siswa->id];
                abort_if(DB::table('desk_attendance_entries')->where($key)->exists(), 409, 'Sudah tercatat pada sesi ini.');
                $daily = Presensi::where('siswa_id', $siswa->id)->whereDate('tanggal', $session['date'])->lockForUpdate()->first();
                abort_if($daily && !in_array($daily->status, ['hadir','terlambat'], true), 409, 'Periksa konflik status pada presensi harian.');
                $face = null;
                if ($match) {
                    $profile = FaceProfile::active()->whereKey($match['profile']->id)->where('subject_type', FaceProfile::SUBJECT_SISWA)
                        ->where('subject_id', $siswa->id)->lockForUpdate()->first();
                    abort_unless($profile && $profile->descriptor_payload === $match['profile']->descriptor_payload
                        && $this->faces->enrollmentEnabledFor($siswa), 409);
                    $image = base64_decode(explode(',', $input['proof_image'], 2)[1] ?? '', true);
                    abort_unless($image && @getimagesizefromstring($image), 422, 'Foto tidak valid.');
                    $proof = $this->faces->storeProofImage($input['proof_image']);
                    abort_unless(Storage::disk('public')->exists($proof), 503);
                    $face = ['method'=>'face', 'profile_id'=>$profile->id, 'proof_path'=>$proof,
                        'proof_url'=>Storage::disk('public')->url($proof), 'location'=>$location,
                        'match_distance'=>$match['distance'], 'similarity_percent'=>$match['similarity_percent'],
                        'server_captured_at'=>now()->toIso8601String()];
                    $profile->update(['last_used_at'=>now()]);
                }
                $now = CarbonImmutable::now(DeskAttendance::ZONE)->startOfSecond();
                abort_unless($now->betweenIncluded($session['open'], $session['close']), 409);
                $status = $now->gt($session['cutoff']) ? 'terlambat' : 'hadir';
                // Presensi is unique per day. Repeated sessions are not checkouts or additional day awards.
                if (!$daily) {
                    $daily = Presensi::create([
                        'siswa_id'=>$siswa->id, 'tanggal'=>$session['date'], 'jam_masuk'=>$now,
                        'status'=>$status, 'is_verified'=>$method === 'manual', 'verified_by'=>$method === 'manual' ? $actor : null,
                        'verified_at'=>$method === 'manual' ? now() : null, 'qr_code_used'=>$parts[3] ?? null,
                        'metadata'=>array_filter(['attendance_method'=>$method, 'desk_source'=>$session['key'], 'face'=>$face]),
                    ]);
                    if ($method !== 'manual') {
                        DB::afterCommit(static function () use ($siswa, $status, $daily) {
                            try {
                                app(GamificationService::class)->awardAttendancePoints($siswa, $status, $daily);
                            } catch (Throwable $error) {
                                report($error);
                            }
                        });
                    }
                }
                if ($parts) {
                    $siswa->recordQrScan();
                }
                DB::table('desk_attendance_entries')->insert($key + [
                    'revision'=>$rule->revision, 'presensi_id'=>$daily->id, 'admin_id'=>$actor, 'method'=>$method,
                    'captured_at'=>$now, 'status'=>$status, 'evidence'=>$face ? json_encode($face, JSON_THROW_ON_ERROR) : null,
                ]);
                return $siswa->nama.' — '.$status;
            });
        } catch (Throwable $e) {
            if ($proof) {
                Storage::disk('public')->delete($proof);
            }
            if ($e instanceof InvalidArgumentException) {
                abort(422, $e->getMessage());
            }
            throw $e;
        }
    }
}
