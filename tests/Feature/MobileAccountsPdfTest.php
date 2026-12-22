<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Siswa;
use App\Models\User;
use App\Models\Materi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileAccountsPdfTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $name): User
    {
        $role = Role::firstOrCreate(['name' => $name], ['display_name' => $name, 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    public function test_accounts_and_rename_boundaries(): void
    {
        $path = '/api/v1/admin/accounts';
        $teacher = $this->staff(User::ROLE_TEACHER);
        Sanctum::actingAs($teacher);
        $this->getJson("$path/pamong")->assertForbidden();
        $admin = $this->staff(User::ROLE_ADMIN);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/capabilities')->assertOk()->assertJsonPath('data.accounts.ortu.can_rename', false);
        $this->getJson("$path/pamong")->assertOk()->assertJsonPath('data.0.id', $teacher->id);
        $this->patchJson("$path/pamong/$teacher->id", ['username' => $admin->username])->assertUnprocessable();
        $this->patchJson("$path/pamong/$teacher->id", ['username' => 'new-pamong'])->assertOk();
        $secret = $this->postJson("$path/pamong/$teacher->id/reset-password", ['confirm' => true, 'admin_password' => 'password'])->assertOk()->json('data.temporary_password');
        $this->postJson('/api/v1/login', ['username' => 'new-pamong', 'password' => $secret])->assertOk();
        foreach (['ortu', 'siswa'] as $role) {
            $this->patchJson("$path/$role/1", ['username' => 'new-login'])->assertConflict();
        }
    }

    public function test_guarded_changes_and_login(): void
    {
        $admin = $this->staff(User::ROLE_ADMIN);
        Sanctum::actingAs($admin);
        $row = Siswa::factory()->create(['nis' => '00120', 'ortu_username' => '00120', 'password' => 'student-pass', 'ortu_password' => 'parent-pass']);
        $qr = $row->generateQrToken();
        (require database_path('identity-guards/2026_10_04_000000_reserve_student_logins.php'))->up();
        config(['app.student_identity_reviewed' => false]);
        $this->getJson('/api/v1/admin/capabilities')->assertJsonPath('data.accounts.siswa.can_rename', false);
        config(['app.student_identity_reviewed' => true]);
        $other = Siswa::factory()->create(['nis' => '00123', 'ortu_username' => 'wali-b']);
        $this->getJson('/api/v1/admin/capabilities')->assertJsonPath('data.accounts.siswa.can_rename', true);
        foreach (['siswa' => '00121', 'ortu' => 'wali-a'] as $role => $login) {
            $this->travel(2)->minutes();
            $path = "/api/v1/admin/accounts/$role/$row->id";
            $data = ['username' => $login, 'current_username' => '00120', 'confirm' => true];
            $this->patchJson($path, ['confirm' => 'true'] + $data)->assertUnprocessable();
            $this->patchJson($path, ['username' => $role === 'siswa' ? '00123' : 'WALI-B'] + $data)->assertUnprocessable();
            $this->patchJson($path, $data)->assertOk()->assertJsonPath('data.id', $row->id);
            $this->patchJson($path, $data)->assertConflict();
            $this->patchJson($path, ['username' => '00120', 'current_username' => $login] + $data)->assertUnprocessable();
            $key = $role === 'siswa' ? 'nis' : 'username';
            $password = $role === 'siswa' ? 'student-pass' : 'parent-pass';
            $this->postJson("/api/v1/$role/login", [$key => '00120', 'password' => $password])->assertUnprocessable();
            $this->postJson("/api/v1/$role/login", [$key => $login, 'password' => $password])->assertOk()->assertJsonPath('data.user.id', $row->id);
            $temporary = $this->postJson("$path/reset-password", ['confirm' => true, 'admin_password' => 'password'])->assertOk()->json('data.temporary_password');
            $this->postJson("/api/v1/$role/login", [$key => $login, 'password' => $temporary])->assertOk();
            $this->postJson("/api/v1/$role/login", [$key => $login, 'password' => $password])->assertUnprocessable();
            try {
                \DB::table('siswa')->where('id', $other->id)->update([$role === 'siswa' ? 'nis' : 'ortu_username' => '00120']);
                $this->fail('Legacy writer reused a historical login');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('reserved student login', $e->getMessage());
            }
        }
        $this->assertSame($row->id, \App\Support\StudentLoginHistory::forImport('00120')->id);
        $import = new class extends \App\Imports\PresensiImport {
            public function historicalRow(): void
            {
                $this->importSiswaRow(['nis' => '00120', 'tanggal' => '2025-03-01', 'status' => 'hadir'], 2, 'Siswa');
            }
        };
        $import->historicalRow();
        $this->assertTrue($row->presensi()->whereDate('tanggal', '2025-03-01')->exists());
        $this->assertSame($qr, $row->refresh()->generateQrToken());
        try {
            Siswa::factory()->create(['nis' => '00120']);
            $this->fail('Student import reused an old NIS');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('reserved student login', $e->getMessage());
        }
        \DB::statement('DROP TRIGGER reserve_student_insert');
        $this->patchJson($path, $data)->assertConflict();
    }

    public function test_reset_requires_confirmation_and_isolates_parent(): void
    {
        Sanctum::actingAs($this->staff(User::ROLE_ADMIN));
        $row = Siswa::factory()->create(['ortu_username' => 'wali-a', 'password' => 'old-student']);
        $student = $row->createToken('s', ['siswa'])->accessToken;
        $parent = $row->createToken('p', ['ortu'])->accessToken;
        $path = "/api/v1/admin/accounts/ortu/$row->id/reset-password";
        $this->postJson($path, ['confirm' => 'true', 'admin_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $response = $this->postJson($path, ['confirm' => true, 'admin_password' => 'password'])->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertTrue(Hash::check($response->json('data.temporary_password'), $row->refresh()->ortu_password));
        $this->assertTrue(Hash::check('old-student', $row->password));
        $this->assertModelExists($student);
        $this->assertModelMissing($parent);
    }

    public function test_upload_and_replace_preserve_other_files(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->staff(User::ROLE_ADMIN));
        $path = '/api/v1/admin/materi';
        $pdf = fn () => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nxref\n0 1\n0000000000 65535 f \ntrailer\n<< /Size 1 >>\nstartxref\n9\n%%EOF\n");
        $this->postJson($path, ['judul' => 'A', 'pdf' => UploadedFile::fake()->createWithContent('bad.pdf', '%PDF-1.4')])->assertUnprocessable();
        $id = $this->postJson($path, ['judul' => 'A', 'pdf' => $pdf()])->assertCreated()->assertJsonPath('data.is_active', false)->json('data.id');
        $item = Materi::findOrFail($id);
        $first = $item->pdf_path[0];
        $this->getJson("/api/v1/materi/$id")->assertNotFound();
        $item->update(['is_active' => true, 'pdf_path' => [$first, ['path' => 'second.pdf']]]);
        $this->getJson("/api/v1/materi/$id")->assertOk()->assertJsonPath('data.pdfs.0.exists', true)
            ->assertJsonPath('data.pdfs.0.url', Storage::disk('public')->url($first['path']));
        $this->assertSame($pdf()->getContent(), Storage::disk('public')->get($first['path']));
        $this->postJson("$path/$id/pdf", ['pdf' => $pdf()])->assertOk();
        $files = $item->refresh()->pdf_path;
        $this->assertSame('second.pdf', $files[1]['path']);
        $this->assertNotSame($first['path'], $files[0]['path']);
        Storage::disk('public')->assertExists([$first['path'], $files[0]['path']]);
    }
}
