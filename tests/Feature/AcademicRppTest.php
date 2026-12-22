<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class AcademicRppTest extends TestCase
{
    use RefreshDatabase;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 20));
        $owner = $this->admin();
        $this->actingAs($owner, 'web');
        $this->id = (string) Str::uuid();
        $unit = [
            'grade' => 'smp_7', 'category' => 'makna_al_quran', 'pos' => 'quran', 'key' => str_repeat('a', 64),
            'title' => '=SUM(1,2)', 'unit' => 'Bacaan pilihan', 'portion' => [2, 5, 8], 'part' => 1,
            'reference' => ['type' => 'ayat', 'source' => 'Edisi contoh', 'context' => 'Surat contoh', 'from' => 1, 'to' => 5],
        ];
        $first = [
            'date' => '2027-01-01', 'start_time' => '19:30', 'end_time' => '20:05', 'rombel' => 'k7-8',
            'minutes' => ['quran' => 35], 'teacher' => "\t@Guru", 'room' => ['name' => 'Aula Timur', 'capacity' => 20],
            'targets' => [$unit, ['grade' => 'smp_8', 'title' => 'Khusus delapan', 'key' => str_repeat('b', 64)] + $unit],
        ];
        $second = ['date' => '2027-01-04', 'teacher' => null, 'room' => null, 'targets' => []] + $first;
        DB::table('kbm_plans')->insert([
            'id' => $this->id, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
            'settings' => json_encode(['semester' => 2, 'start_time' => '19:30']),
            'snapshot' => json_encode(['sessions' => [$first, $second], 'gaps' => []]),
        ]);
    }

    private function admin(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'permissions' => ['*'], 'is_active' => true]);
        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    public function test_session_selection_preserves_calendar_and_uses_existing_revision_contract(): void
    {
        $this->get(route('staff.kbm.rpp', ['id' => $this->id, 'grade' => 'smp_7', 'date' => '2027-01-01', 'rombel' => 'k7-8']))
            ->assertOk()->assertSee('1/2 sesi dengan target')->assertSee('Siap secara struktur')
            ->assertSee('Aula Timur')->assertSee('@Guru')->assertSee('35 menit')->assertSee('Porsi 3/8')
            ->assertSee('Edisi contoh')->assertDontSee('Khusus delapan')->assertDontSee('Guru belum tersedia')
            ->assertSee(route('staff.kbm.draft'))->assertSee('name="from_draft"', false)
            ->assertSee('name="move[piece]"', false)->assertSee('name="reference[target]"', false);
        $this->get(route('staff.kbm.rpp', ['id' => $this->id, 'date' => '2027-01-04']))
            ->assertOk()->assertSee('Perlu ditinjau')->assertSee('Guru belum tersedia')->assertSee('Latihan tanpa target baru');
        $this->assertDatabaseCount('kbm_plans', 1);
    }

    public function test_filtered_csv_has_bom_and_neutralizes_formula_cells(): void
    {
        $response = $this->get(route('staff.kbm.rpp', ['id' => $this->id, 'grade' => 'smp_7', 'format' => 'csv']))
            ->assertOk()->assertDownload('rpp-semester-2.csv');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=SUM(1,2)", $csv);
        $this->assertStringContainsString("' @Guru", $csv);
        $this->assertStringContainsString('2027-01-04', $csv);
        $this->assertStringNotContainsString('Khusus delapan', $csv);
    }

    public function test_published_plan_is_read_only_and_other_admin_cannot_read_or_export(): void
    {
        DB::table('kbm_plans')->where('id', $this->id)->update(['published_at' => now()]);
        $url = route('staff.kbm.rpp', $this->id);
        $this->get($url)->assertOk()->assertSee('Terbit')->assertDontSee('name="from_draft"', false);
        foreach (['date=2027-02-31', 'rombel=bad', 'grade[]=smp_7', 'format=invalid'] as $query) {
            $this->get($url.'?'.$query)->assertStatus(422);
        }
        $this->actingAs($this->admin(), 'web');
        $this->get($url)->assertNotFound();
        $this->get($url.'?format=csv')->assertNotFound();
    }
}
