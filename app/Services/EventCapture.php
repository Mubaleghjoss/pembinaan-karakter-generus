<?php

namespace App\Services;

use App\Models\FaceProfile;
use App\Models\PamongPresensi;
use App\Models\Presensi;
use App\Models\Siswa;
use App\Models\User;
use App\Services\Contracts\PamongQrServiceInterface;
use App\Services\Contracts\QrTokenServiceInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class EventCapture
{
    private const PRESENT = ['hadir', 'terlambat'];
    private const SELECTOR = ['event_source', 'event_id', 'event_version'];

    public function __construct(
        private EventPolicy $policy,
        private DeskAttendance $desk,
        private QrTokenServiceInterface $students,
        private PamongQrServiceInterface $mentors,
        private FaceAttendanceService $faces,
    ) {}

    // Only a genuinely unscoped request can return to the legacy schedule.
    public function publicScan(Request $request, string $method, array $input): ?JsonResponse
    {
        try {
            $keys = array_filter(array_keys($request->all()), static fn ($k) => str_starts_with(strtolower((string) $k), 'event')
                || in_array($k, ['source','version','rule_id'], true));
            if (!$keys) {
                $date = now(DeskAttendance::ZONE)->toDateString();
                if (DB::table('desk_attendance_rules')->where('enabled', true)->where('is_public', true)->exists()) {
                    foreach ($this->policy->candidates($date, $date) as $candidate) {
                        abort_if($candidate['public'] && $candidate['live'] && array_intersect(['qr','face'], $candidate['methods']), 409);
                    }
                }
                return null;
            }
            abort_if($request->is('api/*') || array_diff($keys, self::SELECTOR), 422);
            [$source, $id, $version] = array_map(fn ($key) => $request->input($key), self::SELECTOR);
            abort_unless(in_array($source, ['kbm','activity'], true) && (is_string($id) || is_int($id))
                && strlen((string) $id) <= 36 && is_string($version) && preg_match('/^[a-f0-9]{64}$/D', $version), 422);
            $input['scan_device_info'] = ['method'=>$method, 'user_agent'=>$request->userAgent()];
            $input['scan_ip_address'] = $request->ip();
            $result = $this->identify(compact('source','id','version'), $method, $input, null);
            return response()->json(['success'=>true] + $result)->header('Cache-Control', 'private, no-store');
        } catch (Throwable $e) {
            $code = match (true) {
                $e instanceof ModelNotFoundException => 404,
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                $e instanceof \InvalidArgumentException => 422,
                default => 500,
            };
            if ($code >= 500) {
                report($e);
            }
            return response()->json(['success'=>false, 'message'=>match ($code) {
                409 => 'Pilih ulang kegiatan yang aktif atau periksa presensi yang sudah tercatat.',
                422 => 'Periksa data scan, identitas dan lokasi.',
                default => 'Presensi tidak tersedia.',
            }], $code)->header('Cache-Control', 'private, no-store');
        }
    }

    public function manual(array $event, string $kind, int $id, string $status, User $actor, string $note, bool $correct = false): string
    {
        abort_unless(in_array($kind, ['siswa','pamong'], true) && $id > 0
            && in_array($status, ['hadir','terlambat','izin','sakit','alfa'], true), 422);
        abort_if($correct && trim($note) === '', 422, 'Alasan koreksi wajib diisi.');
        return $this->record($event, $kind, $id, 'manual', $actor, $status, trim($note), $correct)['message'];
    }

    public function scan(array $event, string $method, array $input, User $actor): string
    {
        if ($method === 'face') {
            $input = validator($input, [
                'descriptor'=>'required|array|list|min:32|max:4096', 'descriptor.*'=>'required|numeric',
                'proof_image'=>'required|string|max:4200000', 'location'=>'required|array:lat,lng,accuracy_meters',
                'location.lat'=>'required|numeric|between:-90,90', 'location.lng'=>'required|numeric|between:-180,180',
                'location.accuracy_meters'=>'required|numeric|between:0.1,100000', 'client_captured_at'=>'nullable|date',
            ])->validate();
        } else {
            $input = array_intersect_key($input, array_flip(['qr','token']));
        }
        return $this->identify($event, $method, $input, $actor)['message'];
    }

    private function resolve(array $event, string $method, ?User $actor, bool $correct = false): array
    {
        $s = $this->policy->resolve($event['source'], (string) $event['id']);
        if (!$actor) {
            abort_unless($s['public'], 404);
        } else {
            $user = User::whereKey($actor->id)->where('status', 'active')->lockForUpdate()->first();
            abort_unless($user && !$user->isLocked() && !$user->must_change_password, 403);
            $role = $user->role()->where('is_active', true)->lockForUpdate()->first();
            abort_unless($role && in_array($role->name, User::attendanceRoleNames(), true), 403);
            $flags = $s['officers'][$user->id] ?? [];
            abort_unless($role->name === User::ROLE_ADMIN || (in_array($method, $flags, true)
                && (!$correct || in_array('correct', $flags, true))), 403);
        }
        abort_unless($s['live'] && $s['version'] === ($event['version'] ?? null), 409, 'Jadwal berubah atau ditutup.');
        abort_unless(in_array($method, $s['methods'], true), 403);
        return $s;
    }

    private function identify(array $event, string $method, array $input, ?User $actor): array
    {
        abort_unless(in_array($method, ['qr','face'], true), 422);
        if ($method === 'qr') {
            $raw = $input['token'] ?? $input['qr'] ?? '';
            abort_unless(is_string($raw) && strlen($raw) <= 512, 422);
            $parts = explode(config('qrcode.payload.delimiter', '|'), $raw);
            $parsed = $this->mentors->parsePayload($raw);
            abort_unless($parsed && count($parts) === 5 && (string) $parsed['id'] === $parts[2] && $parsed['id'] > 0
                && $parts[1] === ($parsed['type'] === 'pamong' ? '1' : (string) config('qrcode.payload.version', '1')), 422);
            return $this->record($event, $parsed['type'], $parsed['id'], $method, $actor, input:$input, qr:$parsed);
        }

        // Search outside the transaction, without narrowing to a client-selected person or roster.
        DB::transaction(fn () => $this->resolve($event, $method, $actor));
        $config = $this->faces->config();
        $types = array_filter([$config['enabled_siswa'] ? FaceProfile::SUBJECT_SISWA : null,
            $config['enabled_pamong'] ? FaceProfile::SUBJECT_USER : null]);
        abort_unless($types, 403);
        abort_unless(is_array($input['descriptor'] ?? null) && array_is_list($input['descriptor'])
            && is_array($input['location'] ?? null) && is_string($input['proof_image'] ?? null)
            && strlen($input['proof_image']) <= 4200000, 422);
        $this->faces->validateLocation($input['location']);
        $match = $this->faces->findBestProfileMatch($input['descriptor'], $types);
        abort_unless($match['accepted'] ?? false, 422, 'Wajah tidak cocok.');
        $kind = $match['subject'] instanceof Siswa ? 'siswa' : 'pamong';
        return $this->record($event, $kind, $match['subject']->id, $method, $actor, input:$input, match:$match);
    }

    private function participant(array $s, string $kind, int $id, ?array $qr): Siswa|User
    {
        // Do not reveal roster membership by varying the ID in an unsigned/invalid token.
        $subject = ($kind === 'siswa' ? Siswa::query() : User::query())->whereKey($id)->lockForUpdate()->first();
        if ($qr) {
            abort_unless($subject, 422);
            $this->verifyQr($subject, $qr);
        }
        if ($kind === 'siswa') {
            abort_unless($subject && in_array($id, $s['student_ids'], true)
                && $this->desk->roster($s)->whereKey($id)->lockForUpdate()->first(), 403);
            return $subject;
        }
        abort_unless($subject && $subject->status === 'active' && in_array($id, $s['pamong_ids'], true), 403);
        $user = $subject;
        abort_unless($user && $user->role()->where('name', User::ROLE_TEACHER)->where('is_active', true)->lockForUpdate()->first(), 403);
        if (($s['source'] === 'kbm' && $s['rule']->pamong_mode === 'auto') || ($s['source'] === 'activity' && $s['grades'] !== null)) {
            abort_unless($user->siswa()->active()->whereIn('school_grade', $s['grades'])->lockForUpdate()->first(), 403);
        }
        return $user;
    }

    private function verifyQr(Siswa|User $subject, array $qr): void
    {
        $token = $qr['token'];
        $student = $subject instanceof Siswa;
        $secret = $student ? $subject->qr_secret_salt : config('app.key');
        abort_unless($secret && $token !== '' && ($student ? $this->students->verify($subject, $token)
            : $this->mentors->isPamong($subject) && $this->mentors->verifyToken($subject, $token)), 422);
        $signature = hash_hmac(config('qrcode.encryption.hmac_algorithm', 'sha256'), $subject->id.$token, $secret);
        abort_unless(hash_equals(substr($signature, 0, 16), $qr['hash']), 422, 'QR tidak valid.');
    }

    private function faceEvidence(Siswa|User $subject, array $match, array $input, ?string &$proof): array
    {
        $profile = FaceProfile::active()->whereKey($match['profile']->id)->where('subject_type', FaceProfile::subjectTypeFor($subject))
            ->where('subject_id', $subject->id)->lockForUpdate()->first();
        abort_unless($profile && $profile->descriptor_payload === $match['profile']->descriptor_payload
            && $this->faces->enrollmentEnabledFor($subject) && $match['similarity_percent'] >= $this->faces->config()['match_threshold'], 409);
        $location = $this->faces->validateLocation($input['location']);
        $image = base64_decode(explode(',', $input['proof_image'], 2)[1] ?? '', true);
        $info = $image ? @getimagesizefromstring($image) : false;
        abort_unless($info && strlen($image) <= 3 * 1024 * 1024
            && in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true), 422, 'Foto tidak valid.');
        $proof = 'event-proofs/'.now()->format('Y/m').'/'.\Illuminate\Support\Str::uuid().'.enc';
        abort_unless(Storage::disk('local')->put($proof, \Illuminate\Support\Facades\Crypt::encryptString($image)), 503);
        $profile->forceFill(['last_used_at'=>now()])->save();
        return ['method'=>'face', 'profile_id'=>$profile->id, 'private_proof'=>$proof,
            'location'=>$location, 'match_distance'=>$match['distance'], 'similarity_percent'=>$match['similarity_percent'],
            'client_captured_at'=>$input['client_captured_at'] ?? null, 'server_captured_at'=>now()->toIso8601String()];
    }

    private function record(array $event, string $kind, int $id, string $method, ?User $actor,
        ?string $status = null, string $note = '', bool $correct = false, array $input = [], ?array $qr = null, ?array $match = null): array
    {
        $proof = null;
        try {
            return DB::transaction(function () use ($event, $kind, $id, $method, $actor, $status, $note, $correct, $input, $qr, $match, &$proof) {
                $s = $this->resolve($event, $method, $actor, $correct);
                $subject = $this->participant($s, $kind, $id, $qr);
                $student = $subject instanceof Siswa;
                $table = $student ? 'desk_attendance_entries' : 'desk_pamong_entries';
                $column = $student ? 'siswa_id' : 'user_id';
                $model = $student ? Presensi::class : PamongPresensi::class;
                $key = ['rule_id'=>$s['rule']->id, $column=>$id];
                $entry = DB::table($table)->where($key)->lockForUpdate()->first();
                abort_unless((bool) $entry === $correct, 409, 'Periksa presensi dan pilihan koreksi.');
                $daily = $model::where($column, $id)->whereDate('tanggal', $s['date'])->lockForUpdate()->first();
                $face = $match ? $this->faceEvidence($subject, $match, $input, $proof) : null;
                $now = CarbonImmutable::now(DeskAttendance::ZONE);
                abort_unless($now->betweenIncluded($s['open'], $s['close']), 409);
                $status ??= $now->startOfSecond()->gt($s['cutoff']) ? 'terlambat' : 'hadir';
                $dailyStatus = $status === 'alfa' ? 'alpha' : $status;
                $present = in_array($status, self::PRESENT, true);
                $verified = $method === 'manual';
                $fields = ['status'=>$dailyStatus, 'jam_masuk'=>$present ? $now : null, 'is_verified'=>$verified,
                    'verified_by'=>$verified ? $actor->id : null, 'verified_at'=>$verified ? now() : null];
                if (!$daily) {
                    $scan = array_intersect_key($input, array_flip(['scan_device_info','scan_ip_address']));
                    if ($face) {
                        $scan['scan_location'] = $face['location']['lat'].','.$face['location']['lng'];
                    }
                    $daily = $model::create($fields + [$column=>$id, 'tanggal'=>$s['date'], 'qr_code_used'=>$qr['token'] ?? null,
                        'metadata'=>array_filter(['attendance_method'=>$method,'desk_source'=>$s['key'],'face'=>$face]) + $scan]
                        + ($student ? $scan : []));
                    if ($student && !$verified) {
                        DB::afterCommit(static function () use ($subject, $status, $daily) {
                            try {
                                app(GamificationService::class)->awardAttendancePoints($subject, $status, $daily);
                            } catch (Throwable $e) {
                                report($e);
                            }
                        });
                    }
                } else {
                    // Never rewrite an independent daily record or another event's check-in.
                    $owned = $correct && $entry->presensi_id == $daily->id && ($daily->metadata['desk_source'] ?? null) === $s['key']
                        && $daily->status === ($entry->status === 'alfa' ? 'alpha' : $entry->status)
                        && !DB::table($table)->where('presensi_id', $daily->id)->where('id','!=',$entry->id)->exists();
                    if ($owned && $dailyStatus !== $daily->status) {
                        abort_if(!$present && $daily->jam_keluar, 409);
                        if ($present && $daily->jam_masuk) {
                            unset($fields['jam_masuk']);
                        }
                        $daily->update($fields);
                    } else {
                        abort_unless($dailyStatus === $daily->status || ($present && in_array($daily->status, self::PRESENT, true)),
                            409, 'Periksa konflik status pada presensi harian.');
                    }
                }
                if ($student && $qr) {
                    $subject->recordQrScan();
                }
                $values = ['revision'=>$s['rule']->revision, 'presensi_id'=>$daily->id, 'status'=>$status];
                if ($correct) {
                    DB::table($table)->where('id', $entry->id)->update($values);
                    $entryId = $entry->id;
                } else {
                    $entryId = DB::table($table)->insertGetId($key + $values + ['admin_id'=>$actor?->id ?? 0,
                        'captured_at'=>$now, 'method'=>$method, 'evidence'=>$face ? json_encode($face, JSON_THROW_ON_ERROR) : null]);
                }
                DB::table('desk_event_audit')->insert(['rule_id'=>$key['rule_id'], 'revision'=>$values['revision'],
                    'kind'=>$kind, 'subject_id'=>$id, 'entry_id'=>$entryId, 'actor_id'=>$actor?->id,
                    'action'=>$correct ? 'correct' : 'capture', 'method'=>$method, 'old_status'=>$entry?->status,
                    'status'=>$status, 'note'=>$note === '' ? null : $note, 'created_at'=>$now]);
                $name = $student ? $subject->nama : ($subject->name ?: $subject->username);
                return ['message'=>$name.' — '.$status, ($student ? 'student' : 'pamong')=>[
                    'nama'=>$name, 'jam'=>$now->format('H:i'), 'status'=>$status, 'method'=>$method]];
            });
        } catch (Throwable $e) {
            if ($proof) {
                Storage::disk('local')->delete($proof);
            }
            throw $e;
        }
    }
}
