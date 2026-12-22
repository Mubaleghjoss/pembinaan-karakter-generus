@php
    $stamp = static fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value, 'Asia/Jakarta')->locale('id')->translatedFormat('j M Y, H:i:s') : 'Belum keluar';
@endphp
<section class="pkg-card space-y-2 p-4">
    <h2 class="font-bold">Presensi guru lintas tanggal</h2>
    <p>Pengajuan menunggu keputusan tampil lebih dahulu, lalu tugas terbuka. Semua waktu dalam WIB.</p>
    <details>
        <summary class="cursor-pointer underline">Lupa keluar? Cara koreksi dan perhitungan waktu</summary>
        <p>Ajukan waktu sebenarnya dalam batas sesi. Tugas tetap terbuka sampai disetujui. Rekap hanya menghitung waktu dalam jadwal pada penugasan yang masih terlihat.</p>
    </details>
    @if(session('success')) <p role="status">{{ session('success') }}</p> @endif
</section>
@forelse($records as $record)
    <article class="pkg-card space-y-3 p-4">
        <h3 class="font-bold">{{ $record['name'] ?? 'Guru' }} · {{ $record['start'] ? $stamp($record['start']).' – '.substr($record['end'], 11) : 'Sesi tidak tersedia' }}</h3>
        <dl class="grid gap-2 sm:grid-cols-2">
            <div class="pkg-card-soft p-3"><dt>Masuk</dt><dd class="font-semibold">{{ $stamp($record['in']) }}</dd></div>
            <div class="pkg-card-soft p-3"><dt>Keluar</dt><dd class="font-semibold">{{ $stamp($record['out']) }}</dd></div>
        </dl>
        @if($record['original_in'] !== $record['in'] || $record['original_out'] !== $record['out'])
            <p>Asli: {{ $stamp($record['original_in']) }} – {{ $stamp($record['original_out']) }}</p>
        @endif
        @foreach($record['history'] as $event)
            <details class="pkg-card-soft p-3" @if($event['status'] === 'pending') open @endif>
                <summary class="cursor-pointer font-semibold">{{ ['pending'=>'Menunggu keputusan','approved'=>'Disetujui','rejected'=>'Ditolak'][$event['status']] }} · {{ $stamp($event['requested_at']) }}</summary>
                <p>Sebelumnya: {{ $stamp($event['before_in']) }} – {{ $stamp($event['before_out']) }}</p>
                <p>Usulan: {{ $stamp($event['in']) }} – {{ $stamp($event['out']) }}</p>
                <p>Alasan: {{ $event['reason'] }}</p>
                @if($event['reviewed_at'])
                    <p>Admin ({{ $stamp($event['reviewed_at']) }}): {{ $event['note'] }}</p>
                @elseif($role === 'admin')
                    <form method="post" class="space-y-2" action="{{ route($base.'attendance.save', $event['id']) }}">
                        @csrf @method('PUT')
                        <label>Catatan keputusan <input class="pkg-field" name="note" required maxlength="500"></label>
                        <div class="flex flex-wrap gap-3">
                            <button class="btn-success" name="action" value="approve">Setujui</button>
                            <button class="btn-danger" name="action" value="reject">Tolak</button>
                        </div>
                    </form>
                @endif
            </details>
        @endforeach
        @if($role === 'guru' && ($record['history'][0]['status'] ?? '') !== 'pending')
            @if(!$record['out'] && substr($record['in'], 0, 10) === $today)
                <form method="post" action="{{ route($base.'attendance.save', $record['lesson']) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="version" value="{{ $record['version'] }}">
                    <button class="btn-primary" name="action" value="out">Keluar sekarang</button>
                </form>
            @endif
            @if($record['start'])
                <details><summary>Lupa keluar atau koreksi waktu</summary>
                    <form method="post" class="space-y-2" action="{{ route($base.'attendance.save', $record['lesson']) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="version" value="{{ $record['version'] }}">
                        <p>WIB · contoh 2027-01-04 20:30:00</p>
                        <label>Masuk <input class="pkg-field" required name="in" value="{{ $record['in'] }}"></label>
                        <label>Keluar <input class="pkg-field" required name="out" value="{{ $record['out'] }}"></label>
                        <label>Alasan <input class="pkg-field" required maxlength="500" name="reason"></label>
                        <button class="btn-primary" name="action" value="correct">Ajukan kepada Admin</button>
                    </form>
                </details>
            @endif
        @endif
    </article>
@empty
    <p class="pkg-empty-state">Belum ada presensi guru.</p>
@endforelse
<nav class="pkg-page-actions flex flex-wrap gap-3" aria-label="Halaman presensi guru">
    @if($page > 1)<a class="btn-secondary" href="{{ route($base.'attendance', ['page'=>$page-1]) }}">Sebelumnya</a>@endif
    @if($more)<a class="btn-secondary" href="{{ route($base.'attendance', ['page'=>$page+1]) }}">Berikutnya</a>@endif
</nav>
