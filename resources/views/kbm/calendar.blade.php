<h2 class="text-xl font-bold">{{ $shared ? 'Kalender terbit · SMP dan SMA' : 'Jadwal saya' }}</h2>
<p>{{ $shared ? 'Informasi umum saja. Sesi pribadi tersedia di Jadwal saya.' : 'Pilih sesi untuk melihat materi, perkembangan dan jurnal pribadi.' }}</p>
<div class="grid gap-3 sm:grid-cols-2">
    @foreach(['Hari ini · '.$today => $todayRows, 'Berikutnya' => $upcoming] as $title => $rows)
        <section class="pkg-card space-y-3 p-4">
            <h3 class="font-bold">{{ $title }}</h3>
            @forelse($rows as $row)
                @include('kbm.slot')
            @empty
                <p class="pkg-empty-copy">Tidak ada sesi.</p>
            @endforelse
        </section>
    @endforeach
</div>
<form class="pkg-filter-bar flex flex-wrap items-end gap-3" action="{{ route($base.'index') }}">
    <input type="hidden" name="kalender" value="{{ $shared ? 'terbit' : 'saya' }}">
    <label>Bulan<select class="pkg-field" name="month">
        @foreach(range(1, 12) as $n)
            <option @selected((int)substr($month, 5) === $n)>{{ sprintf('2027-%02d', $n) }}</option>
        @endforeach
    </select></label>
    <button class="btn-primary">Tampilkan</button>
</form>
<div class="grid gap-3 sm:grid-cols-2">
    @forelse($calendar as $row)
        <article class="pkg-card p-4">@include('kbm.slot')</article>
    @empty
        <p class="pkg-empty-state">Belum ada jadwal bulan ini.</p>
    @endforelse
</div>
