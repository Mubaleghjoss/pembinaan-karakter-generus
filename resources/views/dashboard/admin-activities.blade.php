@php
    // This partial renders before the layouts.app view composer supplies mobilePortal.
    $activityPortal = $mobilePortal ?? app(\App\Support\OperationalMobileNavigation::class)->build($user, request());
    $favoriteConfig = $activityPortal['favorites'];
    $activityLabels = $user->isAdmin() ? [
        'active_tasks' => ['Tugas PKG', $karakterByKategori['total'].' tugas aktif'],
        'task_verification' => ['Verifikasi', $totalQueue ? $totalQueue.' menunggu' : 'Lihat antrean'],
        'quran_reading' => ['Baca Qur’an', 'Pantau bacaan'],
        'attendance' => ['Presensi', 'Kehadiran siswa'],
        'materials' => ['Materi', 'Bank materi'],
        'academic_dashboard' => ['KBM', 'Jadwal, guru & RPP'],
        'students' => ['Data Generus', $totalSiswa.' generus'],
        'calendar' => ['Kalender', 'Agenda kegiatan'],
    ] : [];
    $selectedUrls = array_column($favoriteConfig['selected_items'], 'url');
@endphp
<nav class="pkg-panel mb-4 p-4 sm:p-5" aria-label="Kegiatan inti {{ $user->isAdmin() ? 'Admin' : 'Pamong' }}">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <h2 class="font-bold text-gray-900 dark:text-white">Kegiatan utama <span class="sr-only">{{ $user->isAdmin() ? 'Favorit Admin' : 'Favorit Pamong' }}</span></h2>
        <span class="text-xs text-gray-600 dark:text-gray-300">{{ now('Asia/Jakarta')->locale('id')->isoFormat('dddd, D MMMM YYYY') }}</span>
    </div>
    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 sm:gap-3">
        @foreach($favoriteConfig['selected_items'] as $index => $activity)
            @php
                $key = $favoriteConfig['selected_keys'][$index];
                [$label, $caption] = $activityLabels[$key] ?? [$activity['label'], null];
                $useQueue = $key === 'task_verification' && $user->isAdmin() && $queue->isNotEmpty();
            @endphp
            <a href="{{ $useQueue ? '#antrean' : $activity['url'] }}" @if(isset($activity['target'])) target="{{ $activity['target'] }}" rel="noopener" @endif
               class="min-w-0 rounded-xl border border-gray-200 p-3 transition hover:border-teal-500 hover:bg-teal-50 focus-visible:ring-2 focus-visible:ring-teal-500 dark:border-gray-700 dark:hover:bg-teal-900/30">
                @include('layouts.partials.portal-mobile-icon', ['icon' => $activity['icon'], 'iconClass' => 'mb-2 h-6 w-6 text-teal-700 dark:text-teal-300'])
                <span class="block text-sm font-bold text-gray-900 dark:text-white">{{ $label }}</span>
                @if($caption)<span class="mt-1 block text-xs {{ $useQueue && $totalQueue ? 'font-bold text-amber-800 dark:text-amber-300' : 'text-gray-600 dark:text-gray-300' }}">{{ $caption }}</span>@endif
            </a>
        @endforeach
    </div>
    @include('layouts.partials.operational-favorite-editor')
    <details class="mt-1">
        <summary class="cursor-pointer py-2 text-sm font-semibold">Tindakan lainnya</summary>
        @foreach($activityPortal['sheet_sections'] as $group)
            @php
                $remaining = collect($group['items'])->reject(fn ($link) => in_array($link['url'], $selectedUrls, true) && ! ($user->isAdmin() && $link['url'] === route('tugas-pkg.verification') && $queue->isNotEmpty()));
            @endphp
            @if($remaining->isNotEmpty())
                <h3 class="mt-3 text-xs font-bold uppercase">{{ $group['label'] }}</h3>
                <div class="grid gap-2 text-sm sm:grid-cols-2">
                    @foreach($remaining as $link)
                        <a class="rounded-lg p-3 underline hover:bg-gray-100 dark:hover:bg-gray-800" href="{{ $link['url'] }}" @if(isset($link['target'])) target="{{ $link['target'] }}" rel="noopener" @endif>{{ $link['label'] }}</a>
                    @endforeach
                </div>
            @endif
        @endforeach
    </details>
</nav>
