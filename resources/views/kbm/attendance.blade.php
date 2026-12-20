<section class="pkg-card p-4">
    <h2 class="font-bold">Presensi guru lintas tanggal</h2>
    <p>Pengajuan menunggu keputusan tampil lebih dahulu, lalu tugas terbuka. Lupa keluar? Ajukan waktu sebenarnya dalam batas sesi. Tugas tetap terbuka sampai disetujui.</p>
    <p>Rekap hanya menghitung waktu dalam jadwal pada penugasan yang masih terlihat.</p>
    @if(session('success')) <p role="status">{{ session('success') }}</p> @endif
</section>
@forelse($records as $record)
    <article class="pkg-card space-y-3 p-4">
        <h3 class="font-bold">{{ $record['name'] ?? 'Guru' }} · {{ $record['start'] ?? 'Sesi tidak tersedia' }} – {{ $record['end'] }}</h3>
        <p>Sesi: {{ $record['lesson'] }}</p>
        <p>Asli: {{ $record['original_in'] }} – {{ $record['original_out'] ?? 'Belum keluar' }}</p>
        <p>Berlaku: {{ $record['in'] }} – {{ $record['out'] ?? 'Belum keluar' }}</p>
        @foreach($record['history'] as $event)
            <details class="pkg-card-soft p-3" @if($event['status'] === 'pending') open @endif>
                <summary>{{ ['pending'=>'Menunggu keputusan','approved'=>'Disetujui','rejected'=>'Ditolak'][$event['status']] }} · {{ $event['requested_at'] }}</summary>
                <p>Sebelumnya: {{ $event['before_in'] }} – {{ $event['before_out'] ?? 'Belum keluar' }}</p>
                <p>Usulan: {{ $event['in'] }} – {{ $event['out'] }}</p>
                <p>Alasan: {{ $event['reason'] }}</p>
                @if($event['reviewed_at'])
                    <p>Admin ({{ $event['reviewed_at'] }}): {{ $event['note'] }}</p>
                @elseif($role === 'admin')
                    <form method="post" class="space-y-2" action="{{ route($base.'attendance.save', $event['id']) }}">
                        @csrf @method('PUT')
                        <label>Catatan keputusan <input class="pkg-field" name="note" required maxlength="500"></label>
                        <button class="btn-success" name="action" value="approve">Setujui</button>
                        <button class="btn-danger" name="action" value="reject">Tolak</button>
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
<nav class="pkg-page-actions">
    @if($page > 1)<a class="btn-secondary" href="{{ route($base.'attendance', ['page'=>$page-1]) }}">Sebelumnya</a>@endif
    @if($more)<a class="btn-secondary" href="{{ route($base.'attendance', ['page'=>$page+1]) }}">Berikutnya</a>@endif
</nav>
