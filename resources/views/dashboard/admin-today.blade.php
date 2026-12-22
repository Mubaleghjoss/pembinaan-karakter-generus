@if(!empty($adminToday))
    @php
        $planningUrl = route('teacher-planning.index', ['month' => $adminToday['month']]);
        $calendarUrl = route('staff.kbm.index', ['kalender' => 'terbit']);
        $journalUrl = str_starts_with($adminToday['month'], '2027-')
            ? route('academic.monitor', ['month' => $adminToday['month']]) : $calendarUrl;
    @endphp
    <section class="pkg-panel mb-4 p-4 text-sm sm:p-5" aria-labelledby="kbm-today">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="kbm-today" class="font-bold text-gray-900 dark:text-white">KBM hari ini · WIB</h2>
            <a href="{{ $calendarUrl }}" class="font-semibold underline">Jadwal terbit</a>
        </div>
        <p class="mt-1 text-gray-600 dark:text-gray-300">
            @if($adminToday['sessions'])
                {{ $adminToday['sessions'] }} sesi · {{ $adminToday['teachers'] }} guru ditugaskan
                @if($adminToday['students'])
                    · {{ $adminToday['students'] }} siswa aktif di kelas terjadwal
                @endif
            @else
                Belum ada sesi terbit hari ini.
            @endif
        </p>
        @if($adminToday['requests'] || $adminToday['vacant'] || $adminToday['missing'] || $adminToday['pending'])
            <nav aria-label="Prioritas KBM" class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-2 text-amber-800 dark:text-amber-300">
                <strong>Prioritas</strong>
                @if($adminToday['requests'])
                    <a class="underline" href="{{ route('academic.substitutions') }}">Tinjau {{ $adminToday['requests'] }} permintaan pengganti (semua tanggal)</a>
                @endif
                @if($adminToday['vacant'])
                    <a class="underline" href="{{ $planningUrl }}">Isi {{ $adminToday['vacant'] }} sesi tanpa guru utama</a>
                @endif
                @if($adminToday['pending'])
                    <a class="underline" href="{{ $planningUrl }}">Cek {{ $adminToday['pending'] }} penugasan menunggu konfirmasi</a>
                @endif
                @if($adminToday['missing'])
                    <a class="underline" href="{{ $journalUrl }}">Cek {{ $adminToday['missing'] }} sesi selesai tanpa jurnal guru</a>
                @endif
            </nav>
        @endif
    </section>
@endif
