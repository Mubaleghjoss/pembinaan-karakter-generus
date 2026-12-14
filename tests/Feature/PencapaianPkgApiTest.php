<?php

namespace Tests\Feature;

use App\Models\Karakter;
use App\Models\KarakterLuhur;
use App\Models\Presensi;
use App\Models\Role;
use App\Models\Siswa;
use App\Models\SiswaKarakterChecklist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PencapaianPkgApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/pencapaian-pkg';

    protected function beforeRefreshingDatabase(): void
    {
        // Fail closed before RefreshDatabase can run migrate:fresh.
        if (! $this->app->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.driver') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))) {
            throw new \RuntimeException('PencapaianPkgApiTest requires testing with SQLite :memory: and no database URL.');
        }
    }

    public function test_guests_staff_inactive_students_and_unscoped_tokens_cannot_read_achievements(): void
    {
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
        $student = Siswa::factory()->create();
        $role = Role::create(['name' => User::ROLE_ADMIN, 'display_name' => 'Admin', 'is_active' => true]);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $inactive = Siswa::factory()->inactive()->create();

        foreach ([[$admin, ['*']], [$inactive, ['siswa']], [$student, ['mobile-chat']], [$student, ['*']]] as [$actor, $abilities]) {
            Sanctum::actingAs($actor, $abilities);
            $this->getJson(self::ENDPOINT.'?siswa_id='.$student->id)->assertForbidden();
        }
    }

    public function test_it_counts_all_recorded_statuses_and_only_explicitly_mapped_current_submissions(): void
    {
        $student = Siswa::factory()->create();
        $other = Siswa::factory()->create();
        foreach (range(29, 1) as $number) {
            KarakterLuhur::create(['nomor' => $number, 'nama' => 'Karakter '.$number, 'is_active' => $number !== 29]);
        }
        KarakterLuhur::create(['nomor' => 30, 'nama' => 'Di luar katalog']);
        $first = KarakterLuhur::where('nomor', 1)->firstOrFail();
        $second = KarakterLuhur::where('nomor', 2)->firstOrFail();
        $taskA = $this->task('Tugas A', $first->id);
        $taskB = $this->task('Tugas B', $first->id);
        $pendingTask = $this->task('Tugas C', $second->id);
        $legacy = $this->task($first->nama); // A matching name is not a mapping.

        foreach (['hadir', 'terlambat', 'izin', 'sakit', 'alpha'] as $i => $status) {
            Presensi::create([
                'siswa_id' => $student->id, 'tanggal' => '2024-12-0'.($i + 1),
                'status' => $status, 'is_verified' => $i % 2 === 0,
            ]);
        }
        Presensi::create(['siswa_id' => $other->id, 'tanggal' => '2024-12-01', 'status' => 'hadir', 'is_verified' => true]);

        $this->submit($student, $taskA, '2025-01-01', true);
        $this->submit($student, $taskA, '2025-01-02', true);
        $this->submit($student, $taskB, '2025-01-02', true);
        $this->submit($student, $taskB, '2025-01-03', true)->delete();
        $this->submit($student, $pendingTask, '2025-01-02', false);
        $this->submit($student, $legacy, '2025-01-01', true);
        $this->submit($other, $pendingTask, '2025-01-02', true);

        foreach (['siswa', 'ortu'] as $scope) {
            $response = $this->fromToken($student, $scope, '?siswa_id='.$other->id.'&child_id='.$other->id);
            $response->assertOk()->assertJsonPath('data.siswa_id', $student->id)
                ->assertJsonPath('data.presensi', [
                    'label' => 'Presensi tercatat sepanjang waktu',
                    'cakupan' => 'seluruh_catatan_presensi',
                    'total_tercatat' => 5,
                    'status_tercatat' => ['hadir' => 1, 'terlambat' => 1, 'izin' => 1, 'sakit' => 1, 'alpha' => 1, 'lainnya' => 0],
                    'total_terverifikasi' => 3,
                    'status_terverifikasi' => ['hadir' => 1, 'terlambat' => 0, 'izin' => 1, 'sakit' => 0, 'alpha' => 1, 'lainnya' => 0],
                ])
                ->assertJsonPath('data.karakter_luhur.total_karakter', 29)
                ->assertJsonPath('data.karakter_luhur.karakter_terpetakan', 2)
                ->assertJsonPath('data.karakter_luhur.karakter_dengan_pengajuan_terverifikasi', 1)
                ->assertJsonPath('data.karakter_luhur.items.0.nomor', 1)
                ->assertJsonPath('data.karakter_luhur.items.0.tugas_terpetakan', 2)
                ->assertJsonPath('data.karakter_luhur.items.0.pengajuan_terverifikasi', 3)
                ->assertJsonPath('data.karakter_luhur.items.1.pengajuan_terverifikasi', 0)
                ->assertJsonPath('data.karakter_luhur.items.1.pengajuan_menunggu_verifikasi', 1)
                ->assertJsonPath('data.karakter_luhur.items.28.nomor', 29)
                ->assertJsonPath('data.karakter_luhur.items.28.tugas_terpetakan', 0);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }

        $this->assertDatabaseCount('presensi', 6);
        $this->assertDatabaseCount('siswa_karakter_checklist', 7);
        $this->assertNull($legacy->refresh()->karakter_luhur_id);
    }

    public function test_one_admin_mapped_task_counts_only_after_verification_and_only_for_its_student(): void
    {
        $student = Siswa::factory()->create();
        $other = Siswa::factory()->create();
        $role = Role::create(['name' => User::ROLE_ADMIN, 'display_name' => 'Admin', 'is_active' => true]);
        $admin = User::factory()->create(['role_id' => $role->id]);

        foreach (range(1, 29) as $number) {
            KarakterLuhur::create(['nomor' => $number, 'nama' => 'Karakter '.$number]);
        }
        $canonical = KarakterLuhur::where('nomor', 1)->firstOrFail();
        $task = Karakter::create([
            'nama' => 'Tugas uji pemetaan', 'kategori' => 'harian', 'is_active' => true,
            'tanggal_selesai' => today()->addDays(3), 'poin' => 5,
            'jenis_penyelesaian' => 'teks', 'proof_requirement' => 'optional',
        ]);

        $this->fromToken($student, 'siswa')->assertOk()
            ->assertJsonPath('data.karakter_luhur.total_karakter', 29)
            ->assertJsonPath('data.karakter_luhur.karakter_terpetakan', 0)
            ->assertJsonPath('data.karakter_luhur.karakter_dengan_pengajuan_terverifikasi', 0);

        $staffHeaders = $this->tokenHeaders($admin, '*');
        $this->patchJson('/api/v1/admin/tugas-pkg/master/'.$task->id, [
            'karakter_luhur_id' => $canonical->id,
        ], $staffHeaders)->assertOk()->assertJsonPath('data.karakter_luhur_id', $canonical->id);

        $submission = $this->postJson('/api/v1/tugas-pkg/'.$task->id.'/submit', [
            'hasil_teks' => 'Jawaban uji',
        ], $this->tokenHeaders($student, 'siswa'))->assertCreated()
            ->assertJsonPath('data.is_verified', false);
        $checklistId = $submission->json('data.id');
        $this->postJson('/api/v1/tugas-pkg/'.$task->id.'/submit', ['hasil_teks' => 'Retry'],
            $this->tokenHeaders($student, 'siswa'))->assertConflict();

        $this->fromToken($student, 'siswa')->assertOk()
            ->assertJsonPath('data.karakter_luhur.total_karakter', 29)
            ->assertJsonPath('data.karakter_luhur.karakter_terpetakan', 1)
            ->assertJsonPath('data.karakter_luhur.karakter_dengan_pengajuan_terverifikasi', 0)
            ->assertJsonPath('data.karakter_luhur.items.0.id', $canonical->id)
            ->assertJsonPath('data.karakter_luhur.items.0.tugas_terpetakan', 1)
            ->assertJsonPath('data.karakter_luhur.items.0.pengajuan_menunggu_verifikasi', 1)
            ->assertJsonPath('data.karakter_luhur.items.0.pengajuan_terverifikasi', 0);
        $this->fromToken($other, 'siswa')->assertOk()
            ->assertJsonPath('data.karakter_luhur.items.0.pengajuan_menunggu_verifikasi', 0);

        $task->update(['karakter_luhur_id' => KarakterLuhur::where('nomor', 2)->value('id')]);
        $this->getJson('/api/v1/tugas-pkg', $this->tokenHeaders($student, 'siswa'))
            ->assertOk()->assertJsonPath('data.0.karakter_luhur_label', '1. Karakter 1')
            ->assertJsonPath('data.0.tanggal_selesai', today()->addDays(3)->toDateString());
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/pamong/verifikasi/'.$checklistId, [], $staffHeaders)->assertOk()
            ->assertJsonPath('data.is_verified', true);

        $this->fromToken($student, 'siswa')->assertOk()
            ->assertJsonPath('data.siswa_id', $student->id)
            ->assertJsonPath('data.karakter_luhur.total_karakter', 29)
            ->assertJsonPath('data.karakter_luhur.karakter_terpetakan', 1)
            ->assertJsonPath('data.karakter_luhur.karakter_dengan_pengajuan_terverifikasi', 1)
            ->assertJsonPath('data.karakter_luhur.items.0.id', $canonical->id)
            ->assertJsonPath('data.karakter_luhur.items.0.pengajuan_menunggu_verifikasi', 0)
            ->assertJsonPath('data.karakter_luhur.items.0.pengajuan_terverifikasi', 1);
        $this->fromToken($other, 'siswa', '?siswa_id='.$student->id)->assertOk()
            ->assertJsonPath('data.siswa_id', $other->id)
            ->assertJsonPath('data.karakter_luhur.total_karakter', 29)
            ->assertJsonPath('data.karakter_luhur.karakter_terpetakan', 1)
            ->assertJsonPath('data.karakter_luhur.karakter_dengan_pengajuan_terverifikasi', 0)
            ->assertJsonPath('data.karakter_luhur.items.0.pengajuan_menunggu_verifikasi', 0)
            ->assertJsonPath('data.karakter_luhur.items.0.pengajuan_terverifikasi', 0);

        $task->update(['karakter_luhur_id' => null]);
        $url = '/api/v1/pamong/verifikasi/'.$checklistId;
        $this->deleteJson($url, ['reason' => 'Perlu koreksi'], $this->tokenHeaders($admin, '*'))->assertOk();
        $this->fromToken($student, 'siswa')->assertJsonPath('data.karakter_luhur.karakter_dengan_pengajuan_terverifikasi', 0);
        $this->getJson('/api/v1/tugas-pkg/history', $this->tokenHeaders($student, 'ortu'))
            ->assertOk()->assertJsonPath('data.0.id', $checklistId)
            ->assertJsonPath('data.0.verification_reversed', true)
            ->assertDontSee('Perlu koreksi');
        $this->getJson('/api/v1/tugas-pkg/history', $this->tokenHeaders($other, 'siswa'))
            ->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($url, [], $this->tokenHeaders($admin, '*'))->assertOk();
        $this->getJson('/api/v1/tugas-pkg/history', $this->tokenHeaders($student, 'siswa'))
            ->assertOk()->assertJsonPath('data.0.verification_reversed', false);
        $this->fromToken($student, 'ortu')->assertJsonPath('data.karakter_luhur.items.0.pengajuan_terverifikasi', 1)
            ->assertJsonPath('data.karakter_luhur.items.1.pengajuan_terverifikasi', 0);
    }

    public function test_unlinked_history_and_duplicate_day_do_not_add_credit(): void
    {
        $student = Siswa::factory()->create();
        $task = $this->task('Uji');
        $this->submit($student, $task, '2025-01-01', true);
        $link = KarakterLuhur::create(['nomor' => 1, 'nama' => 'Contoh']);
        $task->update(['karakter_luhur_id' => $link->id]);
        $this->submit($student, $task, '2025-01-02 01:00:00', true);
        $this->submit($student, $task, '2025-01-02 02:00:00', true);
        $this->fromToken($student, 'siswa')->assertJsonPath('data.karakter_luhur.items.0.pengajuan_terverifikasi', 1);
    }

    public function test_empty_records_report_zero_and_no_synthetic_catalog_entries(): void
    {
        $this->fromToken(Siswa::factory()->create(), 'siswa')->assertOk()
            ->assertJsonPath('data.presensi.total_tercatat', 0)
            ->assertJsonPath('data.presensi.total_terverifikasi', 0)
            ->assertJsonPath('data.karakter_luhur', [
                'total_karakter' => 0,
                'karakter_terpetakan' => 0,
                'karakter_dengan_pengajuan_terverifikasi' => 0,
                'items' => [],
            ]);
    }

    private function fromToken(Siswa $siswa, string $scope, string $query = ''): TestResponse
    {
        return $this->getJson(self::ENDPOINT.$query, $this->tokenHeaders($siswa, $scope));
    }

    private function tokenHeaders(Siswa|User $actor, string $scope): array
    {
        $this->app['auth']->forgetGuards();
        $token = $actor->createToken('test-mobile', [$scope])->plainTextToken;

        return ['Authorization' => 'Bearer '.$token];
    }

    private function task(string $nama, ?int $canonicalId = null): Karakter
    {
        return Karakter::create(['nama' => $nama, 'kategori' => 'harian', 'karakter_luhur_id' => $canonicalId]);
    }

    private function submit(Siswa $student, Karakter $task, string $date, bool $verified): SiswaKarakterChecklist
    {
        return SiswaKarakterChecklist::create([
            'siswa_id' => $student->id, 'karakter_id' => $task->id,
            'checked_at' => $date, 'verified_at' => $verified ? $date : null,
        ]);
    }
}
