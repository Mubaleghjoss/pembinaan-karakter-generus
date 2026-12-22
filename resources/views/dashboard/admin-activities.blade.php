@php
    $activities = [
        ['Tugas PKG', $karakterByKategori['total'].' tugas aktif', route('tugas-pkg.index'), 'M9 5H5v16h14V5h-4 M9 3h6v4H9z M8 13l3 3 5-6'],
        ['Verifikasi', $totalQueue ? $totalQueue.' menunggu' : 'Lihat antrean', $queue->isNotEmpty() ? '#antrean' : route('tugas-pkg.verification'), 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0 M7 12l3 3 7-7'],
        ['Baca Qur’an', 'Pantau bacaan', route('quran.index'), 'M12 6Q7 3 2 5v14q5-2 10 1 5-3 10-1V5q-5-2-10 1v14 M5 9l4 1 M15 10l4-1'],
        ['Presensi', 'Kehadiran siswa', route('presensi.index'), 'M4 3h16v18H4z M8 7h8 M8 13l3 3 5-5'],
        ['Materi', 'Bank materi', route('materi.index'), 'M4 3h13a2 2 0 0 1 2 2v16H6a2 2 0 0 1-2-2V3 M4 19q0-2 2-2h13 M8 7h7 M8 11h5'],
        ['KBM', 'Jadwal, guru & RPP', route('academic.dashboard'), 'M2 8l10-5 10 5-10 5z M6 10v7q6 5 12 0v-7 M22 8v8'],
        ['Data Generus', $totalSiswa.' generus', route('siswa.index'), 'M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M2 21v-2a7 6 0 0 1 14 0v2 M17 4a4 4 0 0 1 0 7 M18 14q4 1 4 7'],
        ['Kalender', 'Agenda kegiatan', route('calendar.index'), 'M3 5h18v16H3z M7 3v4 M17 3v4 M3 10h18 M7 14h2 M13 14h3 M7 17h2'],
    ];
@endphp
<nav class="pkg-panel mb-4 p-4 sm:p-5" aria-label="Kegiatan inti Admin">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <h2 class="font-bold text-gray-900 dark:text-white">Kegiatan utama</h2>
        <span class="text-xs text-gray-600 dark:text-gray-300">{{ now('Asia/Jakarta')->locale('id')->isoFormat('dddd, D MMMM YYYY') }}</span>
    </div>
    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 sm:gap-3">
        @foreach($activities as [$label, $caption, $href, $path])
            <a href="{{ $href }}" class="min-w-0 rounded-xl border border-gray-200 p-3 transition hover:border-teal-500 hover:bg-teal-50 focus-visible:ring-2 focus-visible:ring-teal-500 dark:border-gray-700 dark:hover:bg-teal-900/30">
                <svg aria-hidden="true" class="mb-2 h-6 w-6 text-teal-700 dark:text-teal-300" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-linejoin="round" stroke-linecap="round" stroke-width="1.7"><path d="{{ $path }}"/></svg>
                <span class="block text-sm font-bold text-gray-900 dark:text-white">{{ $label }}</span>
                <span class="mt-1 block text-xs {{ $label === 'Verifikasi' && $totalQueue ? 'font-bold text-amber-800 dark:text-amber-300' : 'text-gray-600 dark:text-gray-300' }}">{{ $caption }}</span>
            </a>
        @endforeach
    </div>
    <details class="mt-3">
        <summary class="cursor-pointer py-2 text-sm font-semibold">Tindakan lainnya</summary>
        <div class="grid gap-2 text-sm sm:grid-cols-2">
            @foreach(['tugas-pkg.master'=>'Buat Tugas PKG', 'manual-attendance.helper'=>'Bantu Isi Presensi', 'staff.kbm.wizard'=>'Susun jadwal semester', 'staff.kbm.index'=>'Jadwal & jurnal KBM', 'teacher-planning.index'=>'Kelola guru', 'academic.monitor'=>'Laporan akademik'] as $name => $title)
                <a class="rounded-lg p-3 underline hover:bg-gray-100 dark:hover:bg-gray-800" href="{{ route($name) }}">{{ $title }}</a>
            @endforeach
        </div>
    </details>
</nav>
