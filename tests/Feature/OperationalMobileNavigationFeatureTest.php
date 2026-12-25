<?php

namespace Tests\Feature;

use App\Models\PamongPermission;
use App\Models\Role;
use App\Models\User;
use App\Support\OperationalMobileNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class OperationalMobileNavigationFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_receives_fixed_bottom_navigation_and_default_favorites(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN, 'Administrator');
        $navigation = app(OperationalMobileNavigation::class)->build(
            $admin,
            $this->routeRequest('dashboard')
        );

        $this->assertNotNull($navigation);
        $this->assertSame('Portal Admin', $navigation['portal_label']);
        $this->assertSame(
            ['Beranda', 'Data', 'Kegiatan', 'Presensi'],
            array_column($navigation['bottom_items'], 'label')
        );
        $this->assertSame(
            OperationalMobileNavigation::DEFAULT_ADMIN_FAVORITES,
            $navigation['favorites']['selected_keys']
        );
        $this->assertCount(8, $navigation['favorites']['selected_items']);
        $this->assertSame([], $navigation['admin_tabs']);
        $this->assertSame([
            route('dashboard'), route('desk.people'), route('desk.calendar'), route('desk.attendance'),
        ], array_column($navigation['bottom_items'], 'url'));
        $this->assertSame([true, false, false, false], array_column($navigation['bottom_items'], 'active'));
        $sections = collect($navigation['sheet_sections']);
        $this->assertSame([
            'Beranda', 'Data & Akun', 'Kegiatan & KBM', 'Presensi', 'Pembelajaran',
            'Komunikasi', 'Laporan', 'Pengaturan', 'Akun',
        ], $sections->pluck('label')->all());
        $this->assertSame(['Profil', 'ID Card'], array_column($sections->last()['items'], 'label'));
        $links = $sections->pluck('items')->flatten(1)->pluck('url');
        $this->assertSame($links->all(), $links->unique()->values()->all());
        foreach (['admin.doa.index', 'admin.karakter-luhur.index', 'materi.index', 'teacher-materials.index',
            'materi-targets.index', 'quran.index', 'presentations.index', 'laporan-penyaksian.index',
            'catatan-rapat.index', 'settings.index', 'admin.data-pull.index', 'public.index'] as $name) {
            $this->assertContains(route($name), $links);
        }
        $this->assertContains(route('admin.certificate.settings', 1), $links);
    }

    public function test_each_admin_cluster_is_reachable_once_and_only_exposes_its_own_tabs(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN, 'Administrator');
        $menu = app(OperationalMobileNavigation::class);
        $clusters = [
            'Data & Akun' => ['desk.people', 'siswa.index', 'ortu-management.index', 'pamong.index', 'kelas.index', 'admin.generus-registration.index', 'users.index'],
            'Kegiatan & KBM' => ['desk.calendar', 'calendar.index', 'academic.dashboard', 'staff.kbm.wizard', 'staff.kbm.index', 'teacher-planning.index', 'academic.substitutions', 'materi-rpp-journals.index', 'academic.monitor'],
            'Presensi' => ['desk.attendance', 'desk.events', 'presensi.index', 'input', 'manual-attendance.helper', 'pamong-presensi.index', 'staff.kbm.attendance', 'attendance-schedule.index', 'qr.generate'],
            'Laporan' => ['desk.reports', 'export.index', 'staff.kbm.report'],
            'Tugas' => ['tugas-pkg.index', 'tugas-pkg.verification', 'tugas-pkg.master'],
            'Permainan' => ['admin.rpg.index', 'arcade.index', 'admin.boss.index'],
            'Poin' => ['admin.gamification.badges', 'cek-kehadiran.index', 'admin.gamification.transactions'],
            'Chat' => ['pamong.chat.index', 'group-chat.index'],
            'Pengumuman' => ['admin.announcements.index', 'berita.index'],
        ];
        foreach ($clusters as $group => $names) {
            $urls = array_map(static fn ($name) => match ($name) {
                'input' => route('presensi.index', ['tab' => 'input']).'#input',
                'users.index' => route('users.index', ['role' => 'admin']),
                default => route($name),
            }, $names);
            foreach ($urls as $url) {
                $navigation = $menu->build($admin, $this->urlRequest($url), ['verification' => 5, 'journals' => 3, 'chat' => 7]);
                $tabs = collect($navigation['admin_tabs']);
                $this->assertSame($urls, $tabs->pluck('url')->all(), $url);
                $this->assertSame($url, $tabs->sole('active', true)['url'], $url);
                $sections = collect($navigation['sheet_sections']);
                $links = $sections->pluck('items')->flatten(1);
                $this->assertSame([$urls[0]], $links->pluck('url')->intersect($urls)->values()->all());
                $active = $links->sole('active', true);
                $this->assertSame($urls[0], $active['url'], $url);
                if (str_starts_with($names[0], 'desk.')) {
                    $this->assertSame($urls[0], $sections->sole('label', $group)['items'][0]['url']);
                }
                $bottom = collect($navigation['bottom_items']);
                $inBottom = in_array($names[0], ['desk.people', 'desk.calendar', 'desk.attendance'], true);
                $this->assertSame(! $inBottom, $navigation['more_active']);
                $this->assertSame($inBottom ? [$urls[0]] : [], $bottom->where('active', true)->pluck('url')->all());
                $this->assertSame(match ($group) {
                    'Tugas' => 5, 'Kegiatan & KBM' => 3, 'Chat' => 7, default => 0,
                }, $active['badge']);
                if ($group === 'Permainan') {
                    $this->assertSame('_blank', $tabs[1]['target']);
                }
                if ($group === 'Tugas') {
                    $this->assertSame([0, 5, 0], $tabs->pluck('badge')->all());
                }
            }
        }
    }

    public function test_admin_nested_routes_activate_the_correct_legacy_tab_and_standalone_pages_have_none(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN, 'Administrator');
        $menu = app(OperationalMobileNavigation::class);
        foreach (['tugas-pkg.rekap' => 'tugas-pkg.verification', 'tracer-karakter.index' => 'tugas-pkg.verification',
            'pamong.chat.broadcast' => 'pamong.chat.index', 'desk.guru.create' => 'desk.people',
            'presensi.recap' => 'presensi.index'] as $name => $tab) {
            $nav = $menu->build($admin, $this->routeRequest($name));
            $this->assertSame(route($tab), collect($nav['admin_tabs'])->sole('active', true)['url']);
        }
        foreach ([
            route('presensi.index', ['tab' => 'jadwal']) => 'attendance-schedule.index',
            route('pamong.chat.index', ['tab' => 'grup']) => 'group-chat.index',
        ] as $url => $tab) {
            $nav = $menu->build($admin, $this->urlRequest($url));
            $this->assertSame(route($tab), collect($nav['admin_tabs'])->sole('active', true)['url']);
        }
        foreach (['profile.show', 'materi.index', 'settings.index'] as $name) {
            $nav = $menu->build($admin, $this->routeRequest($name));
            $this->assertSame([], $nav['admin_tabs']);
            $this->assertTrue($nav['more_active']);
        }
    }

    public function test_pamong_bottom_navigation_uses_only_allowed_items_and_replaces_missing_slots(): void
    {
        $pamong = $this->userWithRole(User::ROLE_TEACHER, 'Pamong');
        PamongPermission::query()->create([
            'user_id' => $pamong->id,
            'menu_permissions' => [
                'dashboard',
                'calendar',
                'manual_attendance',
                'laporan_penyaksian',
                'materi',
            ],
            'crud_permissions' => [],
        ]);

        $navigation = app(OperationalMobileNavigation::class)->build(
            $pamong->fresh('role'),
            $this->routeRequest('dashboard')
        );

        $labels = array_column($navigation['bottom_items'], 'label');
        $allSheetLabels = collect($navigation['sheet_sections'])->pluck('items')->flatten(1)->pluck('label');

        $this->assertSame('Portal Pamong', $navigation['portal_label']);
        $this->assertSame([], $navigation['admin_tabs']);
        $this->assertSame([], app(OperationalMobileNavigation::class)->build(
            $pamong->fresh('role'), $this->routeRequest('calendar.index')
        )['admin_tabs']);
        $this->assertNotContains('desk_calendar', array_column($navigation['favorites']['available_items'], 'key'));
        $this->assertSame(['Beranda', 'Verifikasi', 'Presensi', 'Akademik'], $labels);
        $this->assertSame(route('dashboard').'#antrean', $navigation['bottom_items'][1]['url']);
        $this->actingAs($pamong)->get(route('dashboard'))->assertOk()
            ->assertSee('id="antrean"', false)->assertSee('Kegiatan inti Pamong')
            ->assertSee(route('laporan-penyaksian.index'))->assertDontSee('Kegiatan inti Admin');
        $this->assertSame(route('calendar.index'), $navigation['bottom_items'][2]['url']);
        $this->assertTrue($allSheetLabels->contains('Materi'));
        $this->assertFalse($allSheetLabels->contains('Siswa'));
        $this->assertFalse($allSheetLabels->contains('Chat'));
        $this->assertFalse($allSheetLabels->contains('Pengaturan'));
        $this->assertCount(4, $navigation['favorites']['selected_keys']);
        $this->assertNotContains('settings', array_column($navigation['favorites']['available_items'], 'key'));
    }

    public function test_pamong_with_very_limited_permission_has_no_locked_or_unauthorized_bottom_item(): void
    {
        $pamong = $this->userWithRole(User::ROLE_TEACHER, 'Pamong');
        PamongPermission::query()->create([
            'user_id' => $pamong->id,
            'menu_permissions' => ['dashboard', 'materi'],
            'crud_permissions' => [],
        ]);

        $navigation = app(OperationalMobileNavigation::class)->build(
            $pamong->fresh('role'),
            $this->routeRequest('dashboard')
        );

        $this->assertSame(['Beranda', 'Akademik'], array_column($navigation['bottom_items'], 'label'));
    }

    public function test_jurnal_rpp_only_appears_when_its_menu_permission_is_selected(): void
    {
        $pamong = $this->userWithRole(User::ROLE_TEACHER, 'Pamong');
        $permission = PamongPermission::query()->create([
            'user_id' => $pamong->id,
            'menu_permissions' => ['dashboard'],
            'crud_permissions' => [],
        ]);

        $navigation = app(OperationalMobileNavigation::class)->build(
            $pamong->fresh('role'),
            $this->routeRequest('dashboard')
        );
        $labels = collect($navigation['sheet_sections'])->pluck('items')->flatten(1)->pluck('label');
        $this->assertFalse($labels->contains('Jurnal RPP'));

        $permission->update([
            'menu_permissions' => ['dashboard', 'rpp_journals'],
            'crud_permissions' => ['rpp_journals' => ['view']],
        ]);

        $navigation = app(OperationalMobileNavigation::class)->build(
            $pamong->fresh(['role', 'pamongPermission']),
            $this->routeRequest('dashboard')
        );
        $labels = collect($navigation['sheet_sections'])->pluck('items')->flatten(1)->pluck('label');
        $this->assertTrue($labels->contains('Jurnal RPP'));
    }

    public function test_guru_does_not_receive_operational_navigation(): void
    {
        $guru = $this->userWithRole(User::ROLE_GURU, 'Guru');

        $this->assertNull(app(OperationalMobileNavigation::class)->build(
            $guru,
            $this->routeRequest('dashboard')
        ));
    }

    public function test_admin_and_pamong_can_save_order_and_reset_only_their_own_authorized_favorites(): void
    {
        $admin = $this->userWithRole(User::ROLE_ADMIN, 'Administrator');
        $pamong = $this->userWithRole(User::ROLE_TEACHER, 'Pamong');

        $this->actingAs($admin)
            ->from(route('dashboard'))
            ->put(route('profile.mobile-menu-favorites.update'), [
                'favorites_present' => '1',
                'favorites' => ['materials', 'dashboard', 'task_verification', 'quran_reading'],
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertSame(
            ['materials', 'dashboard', 'task_verification', 'quran_reading'],
            $admin->fresh()->mobile_menu_favorites
        );

        $this->actingAs($admin)
            ->from(route('dashboard'))
            ->put(route('profile.mobile-menu-favorites.update'), [
                'favorites_present' => '1',
                'favorites' => [
                    'dashboard',
                    'students',
                    'attendance',
                    'task_verification',
                    'materials',
                    'teacher_planning',
                    'settings',
                    'parents',
                    'chat',
                ],
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('favorites');

        $permission = PamongPermission::query()->create([
            'user_id' => $pamong->id,
            'menu_permissions' => ['dashboard', 'materi', 'calendar'],
            'crud_permissions' => ['materi' => ['view']],
        ]);
        $keys = ['calendar', 'materials', 'dashboard', 'presentations'];
        $url = route('profile.mobile-menu-favorites.update');
        $this->actingAs($pamong->fresh('role'))->from(route('dashboard'))
            ->put($url, ['favorites_present' => '1', 'favorites' => $keys])->assertSessionHas('success');
        foreach ([['dashboard'], [...$keys, 'settings'], [...$keys, 'calendar'], [...$keys, 'unknown']] as $invalid) {
            $this->put($url, ['favorites_present' => '1', 'favorites' => $invalid])->assertSessionHasErrors();
        }
        $this->assertSame($keys, $pamong->fresh()->mobile_menu_favorites);
        $this->assertNotSame($keys, $admin->fresh()->mobile_menu_favorites);
        $permission->update(['menu_permissions' => ['dashboard']]);
        $config = app(OperationalMobileNavigation::class)->build($pamong->fresh('role'), $this->routeRequest('dashboard'))['favorites'];
        $this->assertCount(4, $config['selected_keys']);
        $this->assertNotContains('materials', $config['selected_keys']);
        $this->put($url, ['reset' => '1'])->assertSessionHas('success');
        $this->assertNull($pamong->fresh()->mobile_menu_favorites);

        $this->actingAs($admin)
            ->from(route('dashboard'))
            ->put(route('profile.mobile-menu-favorites.update'), ['reset' => '1'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertNull($admin->fresh()->mobile_menu_favorites);
    }

    private function userWithRole(string $roleName, string $displayName): User
    {
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            [
                'display_name' => $displayName,
                'permissions' => $roleName === User::ROLE_ADMIN ? ['*'] : [],
                'is_active' => true,
            ]
        );

        return User::factory()->create([
            'role_id' => $role->id,
            'name' => $displayName.' Test',
        ])->load('role');
    }

    private function routeRequest(string $routeName): Request
    {
        return $this->urlRequest(route($routeName));
    }

    private function urlRequest(string $url): Request
    {
        $request = Request::create($url, 'GET');
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(static fn () => $route);

        return $request;
    }
}
