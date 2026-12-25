<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

class OperationalMobileNavigation
{
    public const MIN_FAVORITES = 4;
    public const MAX_FAVORITES = 8;

    public const DEFAULT_ADMIN_FAVORITES = [
        'active_tasks', 'task_verification', 'quran_reading', 'attendance',
        'materials', 'academic_dashboard', 'students', 'calendar',
    ];

    private const DEFAULT_PAMONG_FAVORITES = [
        'task_verification', 'attendance_helper', 'quran_reading', 'pamong_attendance',
        'materials', 'calendar', 'active_tasks', 'chat',
    ];

    /** Shared by the admin sidebar and mobile menu. */
    public function academicItems(Request $request, int $journalBadge = 0): array
    {
        $links = [
            'academic_dashboard' => ['Dashboard Akademik', 'home', 'academic.dashboard', 'academic.dashboard'],
            'kbm_wizard' => ['Susun Jadwal KBM', 'calendar', 'staff.kbm.wizard', ['staff.kbm.wizard', 'staff.kbm.review', 'staff.kbm.balance*', 'staff.kbm.rpp', 'staff.kbm.draft', 'staff.kbm.release']],
            'kbm_schedule' => ['Jadwal KBM', 'calendar', 'staff.kbm.index', ['staff.kbm.index', 'staff.kbm.show', 'staff.kbm.journal', 'staff.kbm.duty', 'staff.kbm.contact']],
            'teacher_planning' => ['Pendataan & Jadwal Guru', 'calendar', 'teacher-planning.index', 'teacher-planning.*'],
            'substitutions' => ['Persetujuan Guru Pengganti', 'check', 'academic.substitutions', 'academic.substitutions*'],
            'curriculum' => ['Target Kurikulum', 'book', 'materi-targets.index', 'materi-targets.*'],
            'materials' => ['Materi', 'book', 'materi.index', 'materi.*'],
            'teacher_materials' => ['Materi Guru', 'book', 'teacher-materials.index', 'teacher-materials.*'],
            'rpp_journals' => ['Jurnal RPP', 'journal', 'materi-rpp-journals.index', 'materi-rpp-journals.*'],
            'kbm_attendance' => ['Presensi KBM', 'attendance', 'staff.kbm.attendance', 'staff.kbm.attendance*'],
            'academic_monitor' => ['Monitoring & Ekspor', 'report', 'academic.monitor', 'academic.monitor*'],
            'kbm_report' => ['Laporan KBM', 'report', 'staff.kbm.report', ['staff.kbm.report', 'staff.kbm.rapor']],
            'admin_accounts' => ['Akun Admin', 'users', 'users.index', 'users.*'],
        ];

        $items = [];
        foreach ($links as $key => [$label, $icon, $route, $patterns]) {
            if (! \Illuminate\Support\Facades\Route::has($route)) {
                continue;
            }
            $items[$key] = [
                'key' => $key, 'section' => 'Akademik', 'label' => $label, 'icon' => $icon,
                'url' => route($route, $key === 'admin_accounts' ? ['role' => 'admin'] : []),
                'active' => $request->routeIs(...(array) $patterns),
                'badge' => $key === 'rpp_journals' ? $journalBadge : 0,
            ];
        }

        return $items;
    }

    /**
     * Build a mobile navigation payload without running database queries.
     *
     * @param  array{verification?: int, reports?: int, chat?: int, journals?: int}  $badges
     */
    public function build(
        User $user,
        Request $request,
        array $badges = [],
        bool $teacherPortalAvailable = false
    ): ?array {
        if ($user->isGuru()) {
            return null;
        }

        $verificationBadge = (int) ($badges['verification'] ?? 0);
        $reportBadge = (int) ($badges['reports'] ?? 0);
        $chatBadge = (int) ($badges['chat'] ?? 0);
        $journalBadge = (int) ($badges['journals'] ?? 0);
        $items = [];

        $add = function (
            string $section,
            string $key,
            string $label,
            string $icon,
            string $url,
            bool $active,
            bool $allowed,
            int $badge = 0,
            ?string $target = null
        ) use (&$items): void {
            if (! $allowed) {
                return;
            }

            $items[$key] = array_filter([
                'key' => $key,
                'section' => $section,
                'label' => $label,
                'icon' => $icon,
                'url' => $url,
                'active' => $active,
                'badge' => $badge,
                'target' => $target,
            ], static fn ($value) => $value !== null);
        };

        $isAdmin = $user->isAdmin();
        $requiresView = ['presensi', 'jadwal', 'siswa', 'export', 'catatan_rapat', 'group_chat', 'gamification', 'game', 'tracer_bacaan_quran'];
        $can = static fn (string $permission): bool => $user->hasPamongMenuAccess($permission)
            && (! $user->isTeacher() || ! in_array($permission, $requiresView, true) || $user->hasPamongCrudPermission($permission, 'view'));
        $canGeneralAttendance = $isAdmin || $can('presensi');
        $canCalendar = $isAdmin || $can('calendar');
        $canManualAttendance = $isAdmin || $can('manual_attendance');
        $canSchedule = $isAdmin || $can('jadwal');
        $canJournal = app(\App\Services\MateriRppJournalWorkflowService::class)->canUseStaffJournal($user);

        $add($isAdmin ? 'Meja kerja' : 'Data Utama', 'dashboard', 'Dashboard', 'home', route('dashboard'), $request->routeIs('dashboard'), $can('dashboard'));
        if ($isAdmin && ! auth('siswa')->check() && ! auth('ortu')->check()) {
            foreach (['people' => ['Data & Akun', 'users'], 'calendar' => ['Kalender kerja', 'calendar'], 'attendance' => ['Presensi kegiatan', 'attendance'], 'reports' => ['Laporan', 'report']] as $key => [$label, $icon]) {
                $route = 'desk.'.$key;
                if (\Illuminate\Support\Facades\Route::has($route)) {
                    $active = $request->routeIs($route, $route.'.*') || ($key === 'people' && $request->routeIs('desk.guru.*'));
                    $add('Meja kerja', 'desk_'.$key, $label, $icon, route($route), $active, true);
                }
            }
        }
        $add('Data Utama', 'students', 'Siswa', 'users', route('siswa.index'), $request->routeIs('siswa.*'), $can('siswa'));
        $add('Data Utama', 'parents', 'Orang Tua', 'users', route('ortu-management.index'), $request->routeIs('ortu-management.*'), $can('siswa'));
        $add(
            'Data Utama',
            'pamong',
            'Pamong',
            'users',
            route('pamong.index'),
            $request->routeIs('pamong.*') && ! $request->routeIs('pamong-presensi.*') && ! $request->routeIs('pamong.chat.*'),
            $isAdmin
        );
        $add('Data Utama', 'classes', 'Binaan Pamong', 'database', route('kelas.index'), $request->routeIs('kelas.*'), $can('siswa'));
        $add('Data Utama', 'export', 'Ekspor Data', 'export', route('export.index'), $request->routeIs('export.*'), $can('export'));

        if ($isAdmin) {
            $items += $this->academicItems($request, $journalBadge);
        }

        $add('Akademik', 'kbm_schedule', 'Jadwal KBM', 'calendar', route('staff.kbm.index'), $request->routeIs('staff.kbm.index', 'staff.kbm.show'), ! $isAdmin && $canJournal);
        $add('Presensi', 'attendance_helper', 'Bantu Isi Presensi', 'attendance', route('manual-attendance.helper'), $request->routeIs('manual-attendance.helper'), $canManualAttendance && $user->hasPamongCrudPermission('manual_attendance', 'create'));
        if (\Illuminate\Support\Facades\Route::has('desk.events') && !auth('siswa')->check() && !auth('ortu')->check()) {
            $add('Presensi', 'desk_events', 'Petugas acara', 'attendance', route('desk.events'), $request->routeIs('desk.event*'), $isAdmin || $user->isTeacher() || $user->isPengurusPkg());
        }
        $inputTab = $request->routeIs('presensi.index') && $request->query('tab') === 'input';
        $scheduleTab = $isAdmin && $request->routeIs('presensi.index') && $request->query('tab') === 'jadwal';
        $attendanceActive = $request->routeIs($isAdmin ? 'presensi.*' : 'presensi.index') && ! $inputTab && ! $scheduleTab;
        $add('Presensi', 'attendance', 'Presensi Siswa', 'attendance', route('presensi.index'), $attendanceActive, $canGeneralAttendance);
        $add(
            'Presensi',
            'manual_attendance',
            'Input Manual',
            'check',
            route('presensi.index', ['tab' => 'input']).'#input',
            ($request->routeIs('manual-attendance.*') && ! $request->routeIs('manual-attendance.helper')) || $inputTab,
            $canManualAttendance && $canGeneralAttendance
        );
        $add('Presensi', 'attendance_points', 'Poin Kehadiran', 'check', route('cek-kehadiran.index'), $request->routeIs('cek-kehadiran.*'), $can('cek_kehadiran'));
        $add('Presensi', 'pamong_attendance', 'Presensi Pamong', 'attendance', route('pamong-presensi.index'), $request->routeIs('pamong-presensi.*'), $can('pamong_presensi'));
        $add('Presensi', 'attendance_schedule', 'Jadwal Presensi', 'calendar', route('attendance-schedule.index'), $request->routeIs('attendance-schedule.*') || $scheduleTab, $canSchedule);
        $add('Presensi', 'qr', 'QR Code', 'qr', route('qr.generate'), $request->routeIs('qr.*'), $can('qr_generate'));
        $add('Presensi', 'calendar', 'Kalender', 'calendar', route('calendar.index'), $request->routeIs('calendar.*'), $canCalendar);

        $add('Konten & Komunikasi', 'news', 'Berita', 'news', route('berita.index'), $request->routeIs('berita.*'), $can('berita'));
        $add('Konten & Komunikasi', 'materials', 'Materi', 'book', route('materi.index'), $request->routeIs('materi.*'), ! $isAdmin && $can('materi'));
        $add('Konten & Komunikasi', 'presentations', 'Presentasi', 'presentation', route('presentations.index'), $request->routeIs('presentations.*'), $can('materi'));
        $add(
            'Konten & Komunikasi',
            'rpp_journals',
            'Jurnal RPP',
            'journal',
            route('materi-rpp-journals.index'),
            $request->routeIs('materi-rpp-journals.*'),
            ! $isAdmin && $canJournal,
            $journalBadge
        );
        $groupTab = $isAdmin && $request->routeIs('pamong.chat.index') && $request->query('tab') === 'grup';
        $add('Konten & Komunikasi', 'chat', 'Chat', 'chat', route('pamong.chat.index'), $request->routeIs('pamong.chat.*') && ! $groupTab, $can('chat'), $chatBadge);
        $add('Konten & Komunikasi', 'group_chat', 'Grup Chat', 'chat', route('group-chat.index'), $request->routeIs('group-chat.*') || $groupTab, $can('group_chat'), $chatBadge);
        $add('Konten & Komunikasi', 'meeting_notes', 'Catatan Rapat', 'journal', route('catatan-rapat.index'), $request->routeIs('catatan-rapat.*'), $can('catatan_rapat'));

        $add('Tugas PKG', 'active_tasks', 'Daftar Tugas Aktif', 'check', route('tugas-pkg.index'), $request->routeIs('tugas-pkg.index') || $request->routeIs('pr.*'), $can('pr'));
        $add(
            'Tugas PKG',
            'task_verification',
            'Verifikasi Tugas PKG',
            'check',
            route('tugas-pkg.verification'),
            $request->routeIs('tugas-pkg.verification*', 'tracer-karakter.*') || ($isAdmin && $request->routeIs(
                'tugas-pkg.rekap', 'tugas-pkg.detail-siswa', 'tugas-pkg.export', 'tugas-pkg.import*',
                'tugas-pkg.check', 'tugas-pkg.store-check', 'tugas-pkg.history', 'karakter.verification.*'
            )),
            $can('tracer_karakter') && ($isAdmin || $user->isTeacher()),
            $verificationBadge
        );
        $add(
            'Tugas PKG',
            'quran_reading',
            "Tracer Bacaan Al-Qur'an",
            'book',
            route('quran.index'),
            $request->routeIs('quran.*'),
            $can('tracer_bacaan_quran')
        );
        $masterActive = $request->routeIs('tugas-pkg.master', 'karakter.*');
        if ($isAdmin) {
            $masterActive = ($masterActive && ! $request->routeIs('karakter.verification.*'))
                || $request->routeIs('tugas-pkg.store', 'tugas-pkg.update', 'tugas-pkg.toggle-status', 'tugas-pkg.bulk-action');
        }
        $add('Tugas PKG', 'task_master', 'Buat Tugas PKG', 'journal', route('tugas-pkg.master'), $masterActive, $can('tugas_pkg'));
        $add(
            'Tugas PKG',
            'witness_reports',
            'Info Lapor PKG',
            'report',
            route('laporan-penyaksian.index'),
            $request->routeIs('laporan-penyaksian.*'),
            $can('laporan_penyaksian'),
            $reportBadge
        );

        $transactionsActive = $request->routeIs($isAdmin ? 'admin.gamification.transactions*' : 'admin.gamification.transactions');
        $add('Gamifikasi', 'gamification', 'Gamifikasi', 'game', route('admin.gamification.badges'), $request->routeIs('admin.gamification.*') && ! $transactionsActive, $can('gamification'));
        $add('Gamifikasi', 'point_transactions', 'Riwayat Transaksi', 'report', route('admin.gamification.transactions'), $transactionsActive, $can('gamification'));
        $add('Gamifikasi', 'rpg', 'Game 29 Karakter', 'rpg', route('admin.rpg.index'), $request->routeIs('admin.rpg.*'), $can('game'));
        $add('Gamifikasi', 'arcade', 'Pecah Karakter (Arcade)', 'game', route('arcade.index'), $request->routeIs('arcade.*'), $can('game'), 0, '_blank');
        $add('Gamifikasi', 'boss_battle', 'Boss Online', 'game', route('admin.boss.index'), $request->routeIs('admin.boss.*'), $isAdmin);
        $add('Gamifikasi', 'karakter_luhur', 'Bank 29 Karakter', 'book', route('admin.karakter-luhur.index'), $request->routeIs('admin.karakter-luhur.*'), $isAdmin);

        $add('Gamifikasi', 'doa', 'Bank Doa', 'book', route('admin.doa.index'), $request->routeIs('admin.doa.*'), $isAdmin);
        $add('Administrasi', 'announcements', 'Pengumuman Aplikasi', 'news', route('admin.announcements.index'), $request->routeIs('admin.announcements.*'), $isAdmin);
        $add('Administrasi', 'registration', 'Pendaftaran Generus', 'users', route('admin.generus-registration.index'), $request->routeIs('admin.generus-registration.*'), $isAdmin);
        $add('Akademik', 'teacher_planning', 'Pendataan & Jadwal Guru', 'calendar', route('teacher-planning.index'), $request->routeIs('teacher-planning.*'), ! $isAdmin && $can('teacher_scheduling') && $user->hasPamongCrudPermission('teacher_scheduling', 'view'));
        $add('Administrasi', 'settings', 'Pengaturan', 'settings', route('settings.index'), $request->routeIs('settings.*'), $isAdmin);
        $add('Administrasi', 'staging_apk', 'Tautan APK Staging', 'database', route('admin.staging-apk'), $request->routeIs('admin.staging-apk'), $isAdmin && StagingApkLinks::available($request));
        $add('Administrasi', 'data_pull', 'Tarik Data', 'database', route('admin.data-pull.index'), $request->routeIs('admin.data-pull.*'), $isAdmin);
        $add('Administrasi', 'certificate', 'Sertifikat Level', 'card', route('admin.certificate.settings', 1), $request->routeIs('admin.certificate.*'), $isAdmin);

        $add('Halaman Publik', 'public_page', 'Halaman Publik', 'globe', route('public.index'), false, true, 0, '_blank');

        $personalized = $isAdmin || $user->isTeacher();
        $adminTabs = [];
        if ($isAdmin) {
            $admin = (new AdminNavigation())->build($items);
            $sections = $admin['sections'];
            $bottomItems = $admin['bottom'];
            $adminTabs = array_map($this->withoutInternalFields(...), $admin['tabs']);
        } else {
            $sections = collect($items)->groupBy('section')
                ->map(fn ($group, string $label): array => ['label' => $label, 'items' => $group->values()->all()])
                ->values()->all();
            $bottomItems = $personalized ? $this->groupedBottomItems($items) : $this->pamongBottomItems($items);
        }
        foreach ($sections as $index => $section) {
            $sections[$index]['items'] = array_map($this->withoutInternalFields(...), $section['items']);
        }

        $accountItems = [
            [
                'label' => 'Profil',
                'icon' => 'user',
                'url' => route('profile.show'),
                'active' => $request->routeIs('profile.show') || $request->routeIs('profile.update*'),
            ],
        ];

        if ($user->hasAnyRole(User::attendanceRoleNames())) {
            $accountItems[] = [
                'label' => 'ID Card',
                'icon' => 'card',
                'url' => route('profile.id-card'),
                'active' => $request->routeIs('profile.id-card*'),
            ];
        }

        if ($teacherPortalAvailable) {
            $accountItems[] = [
                'label' => 'Portal Guru',
                'icon' => 'book',
                'url' => route('guru.dashboard'),
                'active' => $request->routeIs('guru.*'),
            ];
        }

        $sections[] = [
            'label' => 'Akun',
            'items' => $accountItems,
        ];

        $bottomActive = collect($bottomItems)->contains('active', true);

        return [
            'tone' => $isAdmin ? 'blue' : 'teal',
            'portal_label' => $isAdmin ? 'Portal Admin' : 'Portal Pamong',
            'admin_groups' => $isAdmin,
            'admin_tabs' => $adminTabs,
            'home_url' => $items['dashboard']['url'] ?? route('profile.show'),
            'profile_url' => route('profile.show'),
            'profile_label' => 'profil',
            'user_name' => $user->display_name,
            'user_meta' => $user->operationalRoleLabel(),
            'photo_url' => $user->avatar_url,
            'bottom_items' => collect($bottomItems)->map(fn (array $item): array => $this->withoutInternalFields($item))->values()->all(),
            'more_active' => ! $bottomActive && (collect($items)->contains('active', true) || collect($accountItems)->contains('active', true)),
            'sheet_sections' => $sections,
            'push' => [
                'subscribe_url' => route('pwa.push-subscriptions.store'),
                'unsubscribe_url' => route('pwa.push-subscriptions.destroy'),
                'badge_count' => $items['task_verification']['badge'] ?? 0,
            ],
            'logout_url' => route('logout'),
            'favorites' => $personalized ? $this->favorites($user, $items + [
                'profile' => $accountItems[0],
                'id_card' => $accountItems[1],
            ]) : null,
        ];
    }

    /** Each group opens its first authorized destination; Lainnya retains the full directory. */
    private function groupedBottomItems(array $items): array
    {
        $groups = [
            'Beranda' => ['home', ['dashboard']],
            'Verifikasi' => ['check', ['task_verification', 'witness_reports', 'quran_reading']],
            'Presensi' => ['attendance', ['attendance', 'pamong_attendance', 'attendance_helper', 'manual_attendance', 'attendance_points', 'attendance_schedule', 'qr', 'calendar']],
            'Akademik' => ['book', ['academic_dashboard', 'kbm_schedule', 'materials', 'rpp_journals', 'teacher_planning', 'presentations', 'active_tasks', 'task_master']],
        ];
        $bottom = [];
        foreach ($groups as $label => [$icon, $keys]) {
            $members = collect($keys)->map(fn ($key) => $items[$key] ?? null)->filter();
            $first = $members->first();
            if (! $first) {
                continue;
            }
            $active = $members->contains('active', true);
            if ($label === 'Akademik') {
                $active = $active || collect($items)->where('section', 'Akademik')->except('admin_accounts')->contains('active', true);
            }
            if ($label === 'Verifikasi' && isset($items['dashboard'])) {
                $first['url'] = route('dashboard').'#antrean';
            }
            $bottom[] = array_replace($first, compact('label', 'icon', 'active'));
        }

        return $bottom;
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function pamongBottomItems(array $items): array
    {
        $slots = [
            ['dashboard'],
            ['calendar'],
            ['pamong_attendance', 'attendance', 'manual_attendance', 'attendance_schedule', 'attendance_points'],
            ['task_verification', 'active_tasks', 'task_master', 'witness_reports'],
            ['chat', 'group_chat', 'materials'],
        ];

        $selected = [];
        foreach ($slots as $candidates) {
            foreach ($candidates as $key) {
                if (isset($items[$key]) && ! isset($selected[$key])) {
                    $selected[$key] = $items[$key];
                    if ($key === 'dashboard') {
                        $selected[$key]['label'] = 'Beranda';
                    }
                    break;
                }
            }
        }

        $fallback = [
            'materials',
            'manual_attendance',
            'witness_reports',
            'teacher_planning',
            'rpp_journals',
            'students',
            'news',
            'meeting_notes',
            'gamification',
            'rpg',
        ];

        foreach ($fallback as $key) {
            if (count($selected) >= 5) {
                break;
            }
            if (isset($items[$key]) && ! isset($selected[$key])) {
                $selected[$key] = $items[$key];
            }
        }

        return array_values(array_slice($selected, 0, 5, true));
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function favorites(User $user, array $items): array
    {
        $preferred = $user->isAdmin() ? self::DEFAULT_ADMIN_FAVORITES : self::DEFAULT_PAMONG_FAVORITES;
        $keys = array_keys($items);
        $minimum = min(self::MIN_FAVORITES, count($keys));
        $defaults = collect($preferred)->intersect($keys)->merge($keys)->unique()
            ->take($user->isAdmin() ? self::MAX_FAVORITES : $minimum)->values();
        $selectedKeys = collect($user->mobile_menu_favorites ?? $defaults)
            ->filter(fn ($key): bool => is_string($key) && isset($items[$key]))
            ->unique()->take(self::MAX_FAVORITES)->values();
        if ($selectedKeys->count() < $minimum) {
            $selectedKeys = $selectedKeys->merge($defaults)->unique()->take($minimum)->values();
        }

        return [
            'selected_keys' => $selectedKeys->all(),
            'selected_items' => $selectedKeys
                ->map(fn (string $key): array => $this->withoutInternalFields($items[$key]))
                ->values()
                ->all(),
            'available_items' => collect($keys)
                ->map(fn (string $key): array => [
                    'key' => $key,
                    'label' => $items[$key]['label'],
                    'icon' => $items[$key]['icon'],
                ])
                ->values()
                ->all(),
            'default_keys' => $defaults->all(),
            'min' => self::MIN_FAVORITES,
            'max' => self::MAX_FAVORITES,
            'update_url' => route('profile.mobile-menu-favorites.update'),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function withoutInternalFields(array $item): array
    {
        unset($item['key'], $item['section']);

        return $item;
    }
}
