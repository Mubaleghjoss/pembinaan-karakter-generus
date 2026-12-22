<header class="space-y-2">
    <h2 class="text-xl font-bold">{{ $shared ? 'Kalender terbit · SMP dan SMA' : 'Jadwal saya' }}</h2>
    <p>{{ $shared ? 'Informasi umum saja. Sesi pribadi tersedia di Jadwal saya.' : 'Pilih sesi untuk melihat materi, perkembangan dan jurnal pribadi.' }}</p>
</header>
<div class="grid gap-3 lg:grid-cols-2">
    @foreach(['Hari ini · '.\Carbon\CarbonImmutable::parse($today)->locale('id')->translatedFormat('j F Y') => $todayRows, 'Berikutnya' => $upcoming] as $title => $rows)
        <section class="pkg-card min-w-0 space-y-3 p-4">
            <h3 class="font-bold">{{ $title }}</h3>
            @forelse($rows as $row)
                <div class="pkg-card-soft space-y-2 p-3">@include('kbm.slot')</div>
            @empty
                <p class="pkg-empty-copy">Tidak ada sesi.</p>
            @endforelse
        </section>
    @endforeach
</div>
<form class="pkg-filter-bar flex flex-wrap items-end gap-3" action="{{ route($base.'index') }}">
    <input type="hidden" name="kalender" value="{{ $shared ? 'terbit' : 'saya' }}">
    <label>Bulan<select class="pkg-field" name="month">
        @php
            $monthOptions = collect(['2026-12'])
                ->merge(collect(range(1, 12))->map(fn($n) => sprintf('2027-%02d', $n)))
                ->push($month)
                ->unique()
                ->sort()
                ->values();
        @endphp
        @foreach($monthOptions as $opt)
            <option value="{{ $opt }}" @selected($month === $opt)>{{ \Carbon\CarbonImmutable::parse($opt.'-01')->locale('id')->translatedFormat('F Y') }}</option>
        @endforeach
    </select></label>
    <button class="btn-primary">Tampilkan</button>
</form>
<section class="space-y-3">
    <h3 class="font-bold">{{ \Carbon\CarbonImmutable::parse($month.'-01')->locale('id')->translatedFormat('F Y') }} · {{ count($calendar) }} sesi</h3>
    @forelse($calendar->groupBy('date') as $date => $sessions)
        <details class="pkg-card space-y-3 p-4" @if($date === $today) open @endif>
            <summary class="cursor-pointer font-semibold">{{ \Carbon\CarbonImmutable::parse($date)->locale('id')->translatedFormat('l, j F') }} · {{ count($sessions) }} sesi · mulai {{ substr($sessions->first()['start_time'], 0, 5) }} WIB</summary>
            <div class="grid gap-3 lg:grid-cols-2">
                @foreach($sessions as $row)
                    <article class="pkg-card-soft min-w-0 space-y-2 p-3">@include('kbm.slot')</article>
                @endforeach
            </div>
        </details>
    @empty
        <p class="pkg-empty-state">Belum ada jadwal bulan ini.</p>
    @endforelse
</section>
