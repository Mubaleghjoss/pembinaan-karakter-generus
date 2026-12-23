@php
    $month = $adminToday['month'];
    $tasks = [
        ['Sesi ditolak Guru · mulai hari ini', $adminDesk['declined'], route('desk.calendar', ['date' => $adminDesk['declinedDate'], 'type' => 'declined']).'#day'],
        ['Jurnal Guru belum diisi · sesi selesai hari ini', $adminToday['missing'], Route::has('desk.reports') ? route('desk.reports', compact('month')) : route('staff.kbm.index')],
        ['Profil Generus belum lengkap', $adminDesk['incomplete'], route('siswa.index', ['biodata_status' => 'incomplete', 'status' => 'active'])],
        ['Guru tanpa jadwal terbit · '.$adminDesk['next'], $adminDesk['unscheduled'], route('teacher-planning.index', ['month' => $adminDesk['next']])],
    ];
@endphp
<section class="pkg-panel mb-4 p-4 text-sm text-gray-900 dark:text-white" aria-labelledby="desk-heading">
    <div class="desk-columns">
        <div>
            <h2 id="desk-heading" class="font-bold">Antrean kerja Admin</h2>
            @foreach($tasks as [$label, $count, $url])
                <a href="{{ $url }}" class="desk-link"><span>{{ $label }}</span><strong class="{{ $count ? 'text-amber-800 dark:text-amber-300' : '' }}">{{ $count }}</strong></a>
            @endforeach
            @unless($adminDesk['hasSchedule'])
                <a class="desk-link underline" href="{{ route('desk.calendar', ['month' => $adminDesk['next']]).'#planner' }}">Jadwal bulan depan belum terbit. Susun jadwal</a>
            @endunless
        </div>
        <div>
            <h2 class="font-bold">Agenda terdekat · WIB</h2>
            @forelse($adminDesk['upcoming'] as $entry)
                @php($date = $entry['date'])
                <a class="desk-link" href="{{ Route::has('desk.calendar') ? route('desk.calendar', ['month' => $date->format('Y-m'), 'date' => $date->toDateString()]) : route('calendar.index', ['month' => $date->month, 'year' => $date->year]) }}">
                    <span>{{ $entry['title'] }}</span><time class="shrink-0" datetime="{{ $date->toDateString() }}">{{ $date->translatedFormat('d M Y') }}</time>
                </a>
            @empty
                <p class="py-3">Belum ada agenda mendatang.</p>
            @endforelse
        </div>
    </div>
    <nav class="mt-3 flex flex-wrap items-center gap-2" aria-label="Aksi cepat">
        <a class="btn-primary" href="{{ route('desk.calendar', ['month' => $adminDesk['next']]).'#planner' }}">Susun jadwal</a>
        <a class="btn-secondary" href="{{ route('desk.people', ['type'=>'generus','create'=>'generus']) }}">+ Generus</a>
        <a class="btn-secondary" href="{{ route('desk.guru.create') }}">+ Guru</a>
        <a class="btn-secondary" href="{{ route('desk.attendance') }}">Presensi kegiatan</a>
        @foreach(['desk.people' => 'Data & Akun', 'desk.calendar' => 'Kalender', 'desk.reports' => 'Laporan'] as $name => $label)
            @if(Route::has($name))
                <a class="btn-secondary" href="{{ route($name, $name === 'desk.people' ? ['type' => 'generus'] : compact('month')) }}">{{ $label }}</a>
            @endif
        @endforeach
    </nav>
</section>
