@extends('layouts.app')
@section('title', 'Presensi acara')
@section('content')
@php($selector = $params + ['version'=>$version])
<div class="space-y-5" id="event-desk" data-monitor="{{ route('desk.event.monitor', $selector) }}" data-state="{{ $state }}">
    <header class="pkg-page-header">
        <div><h1 class="pkg-page-heading">{{ $title }}</h1>
            <p class="pkg-page-subheading">{{ $date }} · {{ $start }} WIB · {{ $state }} @if($live) sampai {{ $until }} WIB @endif</p></div>
        <a class="btn-secondary" href="{{ route('desk.events', compact('date')) }}">Daftar acara</a>
    </header>
    @if(session('event_saved'))<p class="pkg-card-soft" role="status">Presensi tersimpan.</p>@endif
    <section class="pkg-panel space-y-3">
        <h2 class="font-bold">Rekap peserta aktif</h2>
        <div class="desk-columns">
            @foreach($counts as $group=>$totals)
                <section class="pkg-card-soft"><h3 class="font-bold">{{ $group }}</h3>
                    <dl class="grid grid-cols-2 gap-2 mt-2">
                        @foreach($totals as $label=>$count)
                            <div><dt class="text-sm">{{ $label }}</dt><dd class="font-bold" data-group="{{ $group }}" data-label="{{ $label }}">{{ $count }}</dd></div>
                        @endforeach
                    </dl>
                </section>
            @endforeach
        </div>
        <p class="text-sm">Alfa mencakup peserta yang otomatis dihitung saat ditutup. Presensi harian tidak diubah oleh hitungan ini.</p>
        <p id="event-update" role="status">Angka diperbarui setiap 10 detik.</p>
        <div class="flex flex-wrap gap-2">
            <a class="btn-secondary" href="{{ route('desk.event', $params + compact('kind')) }}">Muat ulang daftar</a>
            @if($export)
                @foreach(['pdf','xlsx'] as $format)
                    <a class="btn-secondary" href="{{ route('desk.event.export', $selector + compact('format')) }}">Ekspor {{ strtoupper($format) }}</a>
                @endforeach
            @endif
        </div>
    </section>
    <p id="event-result" role="alert"></p>
    <div class="desk-columns">
        @if(in_array('qr', $methods, true))
            <form class="pkg-panel space-y-3" method="post" action="{{ route('desk.event.capture', $selector + ['method'=>'qr']) }}">
                @csrf
                <label>QR peserta · pemindai eksternal<input class="pkg-field" type="password" name="qr" autocomplete="off" required maxlength="512"></label>
                <button class="btn-primary">Periksa QR</button>
            </form>
        @endif
        @if(in_array('face', $methods, true))
            @push('scripts')
                @vite('resources/js/face-attendance.js')
            @endpush
            <section class="pkg-panel space-y-3" data-face-scanner data-csrf-token="{{ csrf_token() }}" data-model-base-path="{{ asset('vendor/human/models') }}"
                data-scan-url="{{ route('desk.event.capture', $selector + ['method'=>'face']) }}">
                <p data-face-status role="status">Wajah harus terdaftar. Izinkan kamera dan lokasi.</p>
                <video class="w-full max-w-sm" data-face-video autoplay playsinline muted></video>
                <canvas data-face-canvas class="hidden"></canvas>
                <span data-face-phase></span> <span data-face-progress></span>
                <button class="btn-primary" type="button" data-face-action="start-scan">Pindai wajah</button>
                <button class="btn-secondary" type="button" data-face-action="stop">Batal</button>
            </section>
        @endif
        @if($window)
            <form class="pkg-panel space-y-3" method="post" action="{{ route('desk.event.window', $selector + ['action'=>$live ? 'close' : 'reopen']) }}">
                @csrf
                <p>{{ $live ? 'Tutup semua metode untuk acara ini, termasuk akses publik.' : 'Buka hanya untuk petugas selama 15 menit, paling lambat hingga akhir hari WIB.' }}</p>
                <label>Alasan<input class="pkg-field" name="note" maxlength="300" required></label>
                <button class="{{ $live ? 'btn-danger' : 'btn-primary' }}">{{ $live ? 'Tutup presensi' : 'Buka ulang' }}</button>
            </form>
        @endif
    </div>
    @if($people)
        <section class="pkg-panel space-y-3">
            <h2 class="font-bold">Peserta · saat halaman dimuat</h2>
            <form class="pkg-filter-bar flex flex-wrap gap-2 items-end" method="get">
                @foreach($params as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
                <label>Kelompok<select class="pkg-field" name="kind"><option value="siswa" @selected($kind==='siswa')>Generus</option><option value="pamong" @selected($kind==='pamong')>Pamong</option></select></label>
                <label>Nama<input class="pkg-field" name="q" maxlength="60" value="{{ $q }}"></label>
                <button class="btn-secondary">Cari</button>
            </form>
            @forelse($people as $person)
                @php($existing = !in_array($person['status'], ['pending','absent'], true))
                <div class="pkg-card-soft space-y-2">
                    <strong>{{ $person['name'] }}</strong> · {{ $labels[$person['status']] ?? ($person['status'] === 'absent' ? 'Alfa otomatis' : 'Belum') }}
                    @if($manual && (!$existing || $correct))
                        <form class="flex flex-wrap gap-2 items-end" method="post" action="{{ route('desk.event.capture', $selector + ['method'=>'manual']) }}">
                            @csrf
                            <input type="hidden" name="kind" value="{{ $kind }}"><input type="hidden" name="subject_id" value="{{ $person['id'] }}">
                            <label>Status<select class="pkg-field" name="status" required>
                                @foreach($labels as $key=>$label)<option value="{{ $key }}" @selected($person['status']===$key)>{{ $label }}</option>@endforeach
                            </select></label>
                            @if($existing)
                                <input type="hidden" name="correct" value="1">
                                <label>Alasan koreksi<input class="pkg-field" name="note" maxlength="300" required></label>
                            @endif
                            <button class="btn-primary">{{ $existing ? 'Koreksi' : 'Catat' }}</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="pkg-empty-state">Tidak ada peserta yang sesuai.</p>
            @endforelse
            {{ $people->links() }}
        </section>
    @endif
</div>
@push('scripts')
<script>
(() => {
    const desk = document.getElementById('event-desk');
    const indicator = document.getElementById('event-update');
    let busy = false;
    async function refresh() {
        if (document.hidden || busy) return;
        busy = true;
        try {
            const response = await fetch(desk.dataset.monitor, {headers:{Accept:'application/json'}, cache:'no-store'});
            if ([401,403,404,409].includes(response.status) || response.redirected) return location.reload();
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (result.state !== desk.dataset.state) return location.reload();
            desk.querySelectorAll('[data-group]').forEach(node => {
                node.textContent = result.counts[node.dataset.group][node.dataset.label];
            });
            indicator.textContent = 'Rekap diperbarui ' + new Date().toLocaleTimeString('id-ID', {timeZone:'Asia/Jakarta'}) + ' WIB';
        } catch {
            indicator.textContent = 'Rekap belum diperbarui. Periksa koneksi.';
        } finally { busy = false; }
    }
    window.showError = message => { document.getElementById('event-result').textContent = message; };
    window.showSuccess = message => { window.showError(message); refresh(); };
    document.addEventListener('visibilitychange', refresh);
    setInterval(refresh, 10000);
})();
</script>
@endpush
@endsection
