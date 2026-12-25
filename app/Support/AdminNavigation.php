<?php

namespace App\Support;

/** Project the already authorized catalog without changing individual tab or favorite state. */
final class AdminNavigation
{
    private const SECTIONS = [
        'Beranda' => ['dashboard'],
        'Data & Akun' => ['desk_people'],
        'Kegiatan & KBM' => ['desk_calendar'],
        'Presensi' => ['desk_attendance'],
        'Pembelajaran' => [
            'curriculum', 'materials', 'teacher_materials', 'presentations', 'active_tasks',
            'quran_reading', 'karakter_luhur', 'doa', 'rpg', 'gamification',
        ],
        'Komunikasi' => ['chat', 'announcements', 'meeting_notes'],
        'Laporan' => ['desk_reports', 'witness_reports'],
        'Pengaturan' => ['settings', 'certificate', 'data_pull', 'staging_apk', 'public_page'],
    ];

    // Each key is both the menu destination and the first tab in its own cluster.
    private const CLUSTERS = [
        'desk_people' => ['students', 'parents', 'pamong', 'classes', 'registration', 'admin_accounts'],
        'desk_calendar' => [
            'calendar', 'academic_dashboard', 'kbm_wizard', 'kbm_schedule', 'teacher_planning',
            'substitutions', 'rpp_journals', 'academic_monitor',
        ],
        'desk_attendance' => [
            'desk_events', 'attendance', 'manual_attendance', 'attendance_helper', 'pamong_attendance',
            'kbm_attendance', 'attendance_schedule', 'qr',
        ],
        'desk_reports' => ['export', 'kbm_report'],
        'active_tasks' => ['task_verification', 'task_master'],
        'rpg' => ['arcade', 'boss_battle'],
        'gamification' => ['attendance_points', 'point_transactions'],
        'chat' => ['group_chat'],
        'announcements' => ['news'],
    ];

    private const MENU_LABELS = [
        'desk_people' => 'Kelola data & akun',
        'desk_calendar' => 'Kalender kegiatan & KBM',
        'desk_attendance' => 'Presensi kegiatan',
        'desk_reports' => 'Rekap & ekspor',
        'active_tasks' => 'Tugas PKG',
        'rpg' => 'Permainan',
        'gamification' => 'Poin & lencana',
        'announcements' => 'Pengumuman & berita',
        'settings' => 'Pengaturan aplikasi',
    ];

    private const BOTTOM = [
        'dashboard' => 'Beranda',
        'desk_people' => 'Data',
        'desk_calendar' => 'Kegiatan',
        'desk_attendance' => 'Presensi',
    ];

    /** @return array{sections: list<array>, bottom: list<array>, tabs: list<array>} */
    public function build(array $items): array
    {
        $sections = $bottom = $tabs = [];
        foreach (self::SECTIONS as $label => $keys) {
            $links = [];
            foreach ($keys as $key) {
                $members = [];
                foreach ([$key, ...(self::CLUSTERS[$key] ?? [])] as $member) {
                    if (isset($items[$member])) {
                        $members[] = $items[$member];
                    }
                }
                if (! $members) {
                    continue;
                }

                // A desk route may be unavailable in a mixed portal session. Never
                // invent a URL; fall back to the first authorized legacy member.
                $link = $members[0];
                $link['label'] = self::MENU_LABELS[$key] ?? $link['label'];
                $link['active'] = in_array(true, array_column($members, 'active'), true);
                // Both chat links carry the same unread count.
                $link['badge'] = max(array_column($members, 'badge'));
                if ($link['active'] && count($members) > 1) {
                    $tabs = $members;
                }
                $links[] = $link;
                if (isset(self::BOTTOM[$key])) {
                    $bottom[] = array_replace($link, ['label' => self::BOTTOM[$key]]);
                }
            }
            $sections[] = ['label' => $label, 'items' => $links];
        }

        return compact('sections', 'bottom', 'tabs');
    }
}
