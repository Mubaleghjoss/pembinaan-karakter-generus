<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MobileUxRegressionTest extends TestCase
{
    public function test_portal_layouts_protect_the_mobile_viewport_and_pause_page_scrolling_for_sidebar(): void
    {
        foreach (['app', 'siswa', 'ortu'] as $layout) {
            $source = file_get_contents(dirname(__DIR__, 2)."/resources/views/layouts/{$layout}.blade.php");

            $this->assertStringContainsString('overflow-x-hidden', $source);
            $this->assertStringContainsString("classList.toggle('overflow-hidden'", $source);
            $this->assertStringContainsString('transition-transform ease-out duration-200', $source);
        }

        $adminLayout = file_get_contents(dirname(__DIR__, 2).'/resources/views/layouts/app.blade.php');
        $this->assertStringContainsString('$tugasPkgGroupExpanded = $tugasPkgGroupActive', $adminLayout);
        $this->assertStringContainsString("! request()->routeIs('tugas-pkg.verification')", $adminLayout);
        $this->assertStringContainsString("x-data=\"{ open: {{ \$tugasPkgGroupExpanded ? 'true' : 'false' }} }\"", $adminLayout);
        $this->assertStringNotContainsString('|| $pendingLaporanPenyaksianCountForSidebar > 0;', $adminLayout);
    }

    public function test_siswa_and_ortu_share_mobile_app_navigation_without_removing_desktop_sidebar(): void
    {
        $root = dirname(__DIR__, 2);
        $navigation = file_get_contents($root.'/resources/views/layouts/partials/portal-mobile-navigation.blade.php');
        $styles = file_get_contents($root.'/resources/css/app.css');

        $this->assertStringContainsString('grid min-h-16 {{ $bottomColumnClass }}', $navigation);
        $this->assertStringContainsString('break-words text-center leading-3', $navigation);
        $this->assertStringContainsString('break-words leading-tight', $navigation);
        $this->assertStringNotContainsString('min-w-0 truncate">{{ $item[\'label\'] }}</span>', $navigation);
        $this->assertStringNotContainsString('max-w-full truncate">{{ $item[\'label\'] }}</span>', $navigation);
        $this->assertStringContainsString('mobileMenuOpen = true', $navigation);
        $this->assertStringContainsString('pkg-portal-mobile-sheet', $navigation);
        $this->assertStringContainsString('env(safe-area-inset-bottom)', $styles);
        $this->assertStringContainsString('.pkg-portal-mobile-chat', $styles);
        $this->assertStringContainsString('Favorit Admin', $navigation);

        $expectedRoutes = [
            'siswa' => [
                'siswa.dashboard',
                'siswa.calendar.index',
                'siswa.tugas-pkg.index',
                'siswa.materi.index',
                'siswa.chat.index',
                'siswa.materi-rpp-journals.index',
                'siswa.kehadiran.index',
                'siswa.gamification.dashboard',
                'siswa.rpg.index',
                'siswa.profile',
                'siswa.kartu',
                'siswa.kartu.print',
                'siswa.biometrik',
            ],
            'ortu' => [
                'ortu.dashboard',
                'ortu.jadwal',
                'ortu.tugas',
                'ortu.materi.index',
                'ortu.chat',
                'ortu.kehadiran',
                'ortu.settings',
                'ortu.biometrik',
            ],
        ];

        foreach ($expectedRoutes as $portal => $routes) {
            $layout = file_get_contents($root."/resources/views/layouts/{$portal}.blade.php");

            $this->assertStringContainsString('viewport-fit=cover', $layout);
            $this->assertStringContainsString('mobileMenuOpen: false', $layout);
            $this->assertStringContainsString("@include('layouts.partials.portal-mobile-navigation')", $layout);
            $this->assertStringContainsString('hidden w-64 flex-col', $layout);
            $this->assertStringContainsString('lg:flex', $layout);
            $this->assertStringContainsString('pkg-portal-mobile-main', $layout);

            foreach ($routes as $route) {
                $this->assertStringContainsString("route('{$route}')", $layout);
            }
        }
    }

    public function test_admin_and_pamong_use_permission_aware_mobile_navigation_without_changing_desktop_sidebar(): void
    {
        $root = dirname(__DIR__, 2);
        $layout = file_get_contents($root.'/resources/views/layouts/app.blade.php');
        $navigation = file_get_contents($root.'/app/Support/OperationalMobileNavigation.php');

        $this->assertStringContainsString('mobileMenuOpen: false', $layout);
        $this->assertStringContainsString("@include('layouts.partials.portal-mobile-navigation')", $layout);
        $this->assertStringContainsString('hidden w-64 flex-col', $layout);
        $this->assertStringContainsString('lg:relative lg:flex', $layout);
        $this->assertStringContainsString('pkg-portal-mobile-main', $layout);
        $this->assertStringContainsString('Portal Admin', $navigation);
        $this->assertStringContainsString('Portal Pamong', $navigation);
        $this->assertStringContainsString('groupedBottomItems', $navigation);
        $this->assertStringContainsString('MIN_FAVORITES = 4', $navigation);
        $this->assertStringContainsString('MAX_FAVORITES = 8', $navigation);
    }

    public function test_chat_views_use_mobile_master_detail_and_visibility_aware_polling(): void
    {
        $views = [
            'resources/views/siswa/chat/index.blade.php',
            'resources/views/ortu/chat/index.blade.php',
            'resources/views/pamong/chat/index.blade.php',
        ];

        foreach ($views as $view) {
            $source = file_get_contents(dirname(__DIR__, 2).'/'.$view);

            $this->assertStringContainsString('visibilitychange', $source);
            $this->assertStringContainsString('pagehide', $source);
            $this->assertStringContainsString('document.hidden', $source);
        }

        $this->assertStringContainsString('closeConversation()', file_get_contents(dirname(__DIR__, 2).'/resources/views/siswa/chat/index.blade.php'));
        $this->assertStringContainsString('closeConversation()', file_get_contents(dirname(__DIR__, 2).'/resources/views/ortu/chat/index.blade.php'));
        $this->assertStringContainsString('pkg-portal-mobile-chat', file_get_contents(dirname(__DIR__, 2).'/resources/views/siswa/chat/index.blade.php'));
        $this->assertStringContainsString('pkg-portal-mobile-chat', file_get_contents(dirname(__DIR__, 2).'/resources/views/ortu/chat/index.blade.php'));
        $this->assertStringContainsString('pkg-portal-mobile-chat', file_get_contents(dirname(__DIR__, 2).'/resources/views/siswa/group-chat/index.blade.php'));
        $this->assertStringContainsString('closePribadiConversation()', file_get_contents(dirname(__DIR__, 2).'/resources/views/pamong/chat/partials/pribadi.blade.php'));
        $this->assertStringContainsString('closeGrupConversation()', file_get_contents(dirname(__DIR__, 2).'/resources/views/pamong/chat/partials/grup.blade.php'));
    }

    public function test_admin_materi_controls_wrap_without_forcing_mobile_horizontal_overflow(): void
    {
        $materi = file_get_contents(dirname(__DIR__, 2).'/resources/views/materi/index.blade.php');
        $folderForm = file_get_contents(dirname(__DIR__, 2).'/resources/views/materi/partials/folder-edit-form.blade.php');

        $this->assertStringContainsString('grid min-w-0 grid-cols-1', $materi);
        $this->assertStringContainsString('class="flex min-w-0 flex-wrap gap-3"', $materi);
        $this->assertStringContainsString('class="min-w-0 flex-1 px-3 py-2 pkg-field text-sm sm:min-w-[200px]"', $materi);
        $this->assertStringContainsString('class="min-w-0 max-w-full px-3 py-2 pkg-field text-sm sm:flex-1"', $materi);
        $this->assertStringContainsString('class="pkg-panel min-w-0 p-4"', $materi);
        $this->assertStringContainsString('class="mt-3 min-w-0 space-y-3', $folderForm);
        $this->assertStringContainsString('w-full min-w-0 max-w-full pkg-field text-sm', $folderForm);
    }

    public function test_lazy_tab_panels_and_mobile_tables_are_enabled(): void
    {
        $tabPanel = file_get_contents(dirname(__DIR__, 2).'/resources/views/components/tab-panel.blade.php');
        $verification = file_get_contents(dirname(__DIR__, 2).'/resources/views/tugas-pkg/verification/index.blade.php');
        $materi = file_get_contents(dirname(__DIR__, 2).'/resources/views/siswa/materi/index.blade.php');

        $this->assertStringContainsString('@if($lazy)', $tabPanel);
        $this->assertStringContainsString('<template x-if=', $tabPanel);
        $this->assertStringContainsString('pkg-mobile-table', $verification);
        $this->assertStringContainsString('pkg-mobile-table', $materi);
        $this->assertStringContainsString('data-label="Target"', $materi);
    }

    public function test_quran_tracer_uses_shared_tabs_and_mobile_safe_scan_forms(): void
    {
        $root = dirname(__DIR__, 2);
        $student = file_get_contents($root.'/resources/views/quran-reading/student-index.blade.php');
        $operational = file_get_contents($root.'/resources/views/quran-reading/operational-index.blade.php');
        $scan = file_get_contents($root.'/resources/views/quran-reading/partials/scan-form.blade.php');
        $scanScript = file_get_contents($root.'/resources/js/quran-scan.js');

        $this->assertStringContainsString('<x-tabs', $student);
        $this->assertStringContainsString(':sync-query="true"', $student);
        $this->assertStringContainsString("id=\"rekap\"", $student);
        $this->assertStringContainsString("id=\"input\"", $student);
        $this->assertStringContainsString("id=\"scan\"", $student);
        $this->assertStringContainsString('<x-tabs', $operational);
        $this->assertStringContainsString(':sync-query="true"', $operational);
        $this->assertStringContainsString("\$capabilities['create']", $operational);
        $this->assertStringContainsString('data-quran-input-form', $operational);
        $this->assertStringContainsString("'collapsed' => (bool) \$selectedSiswa", $operational);
        $this->assertStringContainsString('data-quran-student-picker', file_get_contents($root.'/resources/views/quran-reading/partials/student-picker.blade.php'));
        $this->assertStringNotContainsString('capture="environment"', $scan);
        $this->assertStringContainsString('Scan QR cepat', $scan);
        $this->assertStringContainsString('data-quran-quick-camera-open', $scan);
        $this->assertStringContainsString('data-quran-quick-file', $scan);
        $this->assertStringContainsString('sessionStorage.setItem', $scanScript);
        $this->assertStringContainsString('fetchWithFreshCsrf', $scanScript);
        $this->assertStringNotContainsString('Scan lembar lengkap', $scan);
        $this->assertStringNotContainsString('Gunakan foto atau PDF seluruh lembar', $scan);
        $this->assertStringNotContainsString('data-quran-pdf-file', $scan);
        $this->assertStringNotContainsString('data-quran-scan-form', $scan);
        $this->assertStringNotContainsString("import('pdfjs-dist')", $scanScript);
        $this->assertStringNotContainsString('data-quran-mode-panel', $scan);
        $this->assertStringNotContainsString('data-quran-pdf-file', $scanScript);
        $this->assertStringNotContainsString('overflow-x-auto', $scan);
    }

    public function test_pamong_assignment_board_has_touch_and_mobile_safe_controls(): void
    {
        $root = dirname(__DIR__, 2);
        $view = file_get_contents($root.'/resources/views/pamong/assign.blade.php');
        $script = file_get_contents($root.'/resources/js/pamong-assignment-board.js');
        $styles = file_get_contents($root.'/resources/css/app.css');

        $this->assertStringContainsString('data-pamong-assignment-board', $view);
        $this->assertStringContainsString('data-board-draft-bar', $view);
        $this->assertStringContainsString('data-board-action-dialog', $view);
        $this->assertStringContainsString("addEventListener('pointerdown'", $script);
        $this->assertStringContainsString('data-column-id', $script);
        $this->assertStringContainsString('prefers-reduced-motion', $styles);
        $this->assertStringContainsString('scroll-snap-type: x mandatory', $styles);
        $this->assertStringContainsString('env(safe-area-inset-bottom)', $styles);
    }

    public function test_student_and_materi_lists_use_compact_mobile_cards_without_changing_desktop_tables(): void
    {
        $root = dirname(__DIR__, 2);
        $students = file_get_contents($root.'/resources/views/siswa/partials/data.blade.php');
        $materi = file_get_contents($root.'/resources/views/materi/index.blade.php');

        $this->assertStringContainsString('class="pkg-cards-mobile"', $students);
        $this->assertStringContainsString('class="pkg-table-desktop overflow-x-auto pkg-mobile-table"', $students);
        $this->assertStringContainsString('x-data="{ detailsOpen: false }"', $students);
        $this->assertStringContainsString('@click="detailsOpen = !detailsOpen"', $students);
        $this->assertStringContainsString(':aria-expanded="detailsOpen.toString()"', $students);
        $this->assertStringContainsString(':aria-controls="`student-mobile-details-${student.id}`"', $students);
        $this->assertStringContainsString('x-cloak x-show="detailsOpen"', $students);
        $this->assertStringContainsString('Tampilkan detail dan aksi', $students);
        $this->assertStringContainsString('Lihat Biodata', $students);
        $this->assertStringContainsString('pkg-data-card-title" x-text="student.nama"', $students);
        $this->assertStringContainsString('pkg-data-card-sub" x-text="student.nis', $students);
        $this->assertStringContainsString("hasPamongCrudPermission('siswa', 'edit')", $students);
        $this->assertStringContainsString("hasPamongCrudPermission('siswa', 'delete')", $students);
        $this->assertStringContainsString('openAlumniModal(student)', $students);

        $this->assertStringContainsString('class="pkg-cards-mobile"', $materi);
        $this->assertStringContainsString('class="pkg-table-desktop pkg-card"', $materi);
        $this->assertStringContainsString('x-data="{ detailsOpen: false }"', $materi);
        $this->assertStringContainsString('@click="detailsOpen = !detailsOpen"', $materi);
        $this->assertStringContainsString(':aria-expanded="detailsOpen.toString()"', $materi);
        $this->assertStringContainsString('aria-controls="materi-mobile-details-{{ $item->id }}"', $materi);
        $this->assertStringContainsString('x-cloak x-show="detailsOpen"', $materi);
        $this->assertStringContainsString('pkg-data-card-title', $materi);
        $this->assertStringContainsString('Str::limit($item->deskripsi, 100)', $materi);
        $this->assertStringContainsString('Tampilkan detail dan aksi', $materi);
        $this->assertStringContainsString('Lihat Detail', $materi);
        $this->assertStringContainsString("route('materi.edit', \$item)", $materi);
        $this->assertStringContainsString("route('materi.toggle-status', \$item)", $materi);
    }

    public function test_mobile_disclosures_have_a_consistent_state_indicator_and_close_sibling_cards(): void
    {
        $root = dirname(__DIR__, 2);
        $styles = file_get_contents($root.'/resources/css/app.css');
        $students = file_get_contents($root.'/resources/views/siswa/partials/data.blade.php');
        $materi = file_get_contents($root.'/resources/views/materi/index.blade.php');
        $users = file_get_contents($root.'/resources/views/users/index.blade.php');
        $verification = file_get_contents($root.'/resources/views/tugas-pkg/verification/index.blade.php');

        $this->assertStringContainsString('.pkg-mobile-disclosure[open] > summary::after', $styles);
        $this->assertStringContainsString("closest('a, button, input, label, form')", $students);
        $this->assertStringContainsString("closest('a, button, input, label, form')", $materi);
        $this->assertStringContainsString("closest('a, button, input, label, form')", $users);
        $this->assertStringContainsString("detailsOpen ? 'rotate-180' : ''", $students);
        $this->assertStringContainsString("detailsOpen ? 'rotate-180' : ''", $materi);
        $this->assertStringContainsString('name="pkg-mobile-card" class="pkg-mobile-disclosure', $verification);
    }

    public function test_interactive_tables_use_mobile_cards_or_an_explicit_mobile_alternative(): void
    {
        $root = dirname(__DIR__, 2);
        $viewsRoot = $root.'/resources/views';
        $unexpected = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($viewsRoot));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());
            $relativePath = str_replace(str_replace('\\', '/', $viewsRoot).'/', '', $path);
            $source = file_get_contents($file->getPathname());

            if (! str_contains($source, '<table')) {
                continue;
            }

            if (str_contains($relativePath, '/pdf.blade.php')
                || str_contains($relativePath, '/pdf/')
                || str_contains($relativePath, 'export-pdf.blade.php')
                || str_contains($source, 'pkg-mobile-table')
                // Pasangan .pkg-cards-mobile / .pkg-table-desktop adalah alternatif
                // mobile resmi (didefinisikan di resources/css/app.css): kartu tampil
                // di bawah 768px, tabel hanya dari 768px ke atas.
                || (str_contains($source, 'pkg-cards-mobile') && str_contains($source, 'pkg-table-desktop'))
                || (str_contains($source, 'lg:hidden') && str_contains($source, 'lg:block'))) {
                continue;
            }

            if ($relativePath === 'materi-targets/index.blade.php') {
                $this->assertStringContainsString('overflow-x-auto', $source);
                $this->assertStringContainsString('sticky left-0', $source);

                continue;
            }

            $unexpected[] = $relativePath;
        }

        $this->assertSame([], $unexpected, 'Tabel interaktif berikut belum memiliki tata letak mobile: '.implode(', ', $unexpected));
    }

    public function test_audited_admin_menu_views_use_compact_mobile_patterns(): void
    {
        $root = dirname(__DIR__, 2);
        $mobileTableViews = [
            'admin/chat-groups/index',
            'admin/gamification/analytics',
            'admin/gamification/badges',
            'admin/gamification/levels',
            'admin/gamification/transactions',
            'pamong/activity-log',
            'pamong/permissions-index',
            'pamong/partials/akun',
            'pamong/partials/data',
            'pamong/partials/permissions',
            'pamong/partials/qr',
            'pamong/show',
            'settings/backup',
            'siswa/accounts',
            'tugas-pkg/verification/karakter-harian',
        ];

        foreach ($mobileTableViews as $view) {
            $source = file_get_contents($root."/resources/views/{$view}.blade.php");

            $this->assertStringContainsString('pkg-mobile-table', $source, "Pola kartu mobile hilang dari {$view}.");
            $this->assertStringContainsString('data-label=', $source, "Label mobile hilang dari {$view}.");
        }

        $news = file_get_contents($root.'/resources/views/berita/index.blade.php');
        $this->assertStringContainsString('pkg-page-header', $news);
        $this->assertStringContainsString('pkg-filter-bar', $news);
        $this->assertStringContainsString('pkg-card', $news);

        $gamificationNavigation = file_get_contents($root.'/resources/views/admin/gamification/partials/navigation.blade.php');
        $styles = file_get_contents($root.'/resources/css/app.css');
        $this->assertStringContainsString('pkg-subnav-scroll', $gamificationNavigation);
        $this->assertStringContainsString('.pkg-subnav-scroll', $styles);

        foreach (['analytics', 'badges', 'levels', 'transactions'] as $view) {
            $source = file_get_contents($root."/resources/views/admin/gamification/{$view}.blade.php");
            $this->assertStringContainsString("@include('admin.gamification.partials.navigation')", $source);
        }
    }

    public function test_attendance_schedule_cards_stay_inside_the_mobile_viewport(): void
    {
        $index = file_get_contents(dirname(__DIR__, 2).'/resources/views/attendance-schedule/index.blade.php');
        $form = file_get_contents(dirname(__DIR__, 2).'/resources/views/attendance-schedule/form.blade.php');

        $this->assertStringContainsString('w-full min-w-0 max-w-7xl', $index);
        $this->assertStringContainsString('min-w-0 max-w-full overflow-hidden', $index);
        $this->assertStringContainsString('grid w-full grid-cols-1', $index);
        $this->assertStringContainsString('w-full min-w-0 max-w-4xl', $form);
        $this->assertStringContainsString('pkg-panel-lg min-w-0 p-4', $form);
    }

    public function test_login_pages_offer_clean_direct_role_switching(): void
    {
        $root = dirname(__DIR__, 2);
        $layout = file_get_contents($root.'/resources/views/layouts/auth.blade.php');
        $switcher = file_get_contents($root.'/resources/views/auth/partials/role-switcher.blade.php');

        $this->assertStringContainsString('pkg-auth-appbar', $layout);
        $this->assertStringContainsString('data-auth-theme-toggle', $layout);
        $this->assertStringContainsString("route('public.index')", $layout);

        foreach (['siswa.login', 'ortu.login', 'login'] as $route) {
            $this->assertStringContainsString("'route' => '{$route}'", $switcher);
        }

        foreach (['login', 'siswa-login', 'ortu-login'] as $view) {
            $source = file_get_contents($root."/resources/views/auth/{$view}.blade.php");
            $this->assertStringContainsString("@include('auth.partials.role-switcher'", $source);
            $this->assertStringContainsString("@section('auth_public_navigation', 'false')", $source);
        }
    }

    public function test_pkg_verification_navigation_stays_on_one_mobile_row(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/resources/views/tugas-pkg/verification/index.blade.php');
        $navigation = file_get_contents(dirname(__DIR__, 2).'/resources/views/tugas-pkg/verification/partials/navigation.blade.php');
        $verificationTab = file_get_contents(dirname(__DIR__, 2).'/resources/views/tugas-pkg/verification/partials/verification-tab.blade.php');

        $headerPosition = strpos($source, '<div class="pkg-page-header">');
        $navigationPosition = strpos($source, "@include('tugas-pkg.verification.partials.navigation')");
        $analyticsPosition = strpos($source, 'Analitik Keaktifan Pamong');

        $this->assertStringContainsString('sticky top-0 z-30', $navigation);
        $this->assertStringContainsString('flex min-w-max flex-nowrap gap-2 sm:gap-3', $navigation);
        $this->assertStringContainsString('role="tablist"', $navigation);
        $this->assertStringContainsString("'pkg-tab-link pkg-tab-link-active'", $navigation);
        $this->assertStringNotContainsString('pkg-filter-bar mb-6 flex flex-nowrap', $source);
        $this->assertNotFalse($headerPosition);
        $this->assertNotFalse($navigationPosition);
        $this->assertNotFalse($analyticsPosition);
        $this->assertLessThan($headerPosition, $navigationPosition);
        $this->assertLessThan($analyticsPosition, $navigationPosition);

        $filterClosePosition = strpos($verificationTab, '</x-collapsible-section>');
        $checklistPosition = strpos($verificationTab, '@if(isset($checklists))');
        $this->assertSame(1, substr_count($verificationTab, '<x-collapsible-section'));
        $this->assertSame(1, substr_count($verificationTab, '</x-collapsible-section>'));
        $this->assertNotFalse($filterClosePosition);
        $this->assertNotFalse($checklistPosition);
        $this->assertLessThan($checklistPosition, $filterClosePosition);
        $this->assertStringContainsString('grid grid-cols-3 gap-2', $verificationTab);
        $this->assertStringContainsString('Pilih semua kiriman di halaman ini', $verificationTab);

        $mobileCard = file_get_contents(dirname(__DIR__, 2).'/resources/views/tugas-pkg/verification/partials/mobile-checklist-card.blade.php');
        $this->assertStringContainsString('Lihat jawaban dan bukti', $mobileCard);
        $this->assertStringContainsString('grid grid-cols-2 gap-2', $mobileCard);

        foreach (['rekap', 'history', 'detail-siswa'] as $view) {
            $relatedView = file_get_contents(dirname(__DIR__, 2)."/resources/views/tugas-pkg/verification/{$view}.blade.php");
            $this->assertStringContainsString('pkg-mobile-table overflow-x-auto', $relatedView);
            $this->assertStringContainsString('data-label=', $relatedView);
        }
    }

    public function test_assignment_board_errors_and_shared_notifications_stay_visible(): void
    {
        $root = dirname(__DIR__, 2);
        $board = file_get_contents($root.'/resources/views/pamong/assign.blade.php');
        $boardScript = file_get_contents($root.'/resources/js/pamong-assignment-board.js');
        $appScript = file_get_contents($root.'/resources/js/app.js');
        $styles = file_get_contents($root.'/resources/css/app.css');

        $this->assertStringContainsString('data-save-error', $board);
        $this->assertStringContainsString('this.showSaveError(message)', $boardScript);
        $this->assertStringContainsString('data-pkg-notification-stack', $appScript);
        $this->assertStringNotContainsString('fixed top-4 right-4 p-4 rounded-lg shadow-lg z-50', $appScript);
        $this->assertStringContainsString('.pkg-notification-stack--with-header', $styles);
        $this->assertStringContainsString('top: 5rem;', $styles);
        $this->assertStringContainsString('z-index: 90;', $styles);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $styles);
    }
}
