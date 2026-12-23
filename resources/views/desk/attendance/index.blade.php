@extends('layouts.app')
@section('title', 'Presensi otomatis')
@section('content')
<div class="space-y-5">
    <header class="pkg-page-header">
        <div><h1 class="pkg-page-heading">Presensi Generus</h1>
            <p class="pkg-page-subheading">{{ $title ?? 'Pilih sesi KBM atau kegiatan dari kalender untuk mengatur presensi otomatis.' }}</p>
        </div>
        <a class="btn-secondary" href="{{ route('desk.calendar') }}">Buka kalender</a>
    </header>
    @if(session('success'))
        <p role="status" class="pkg-card-soft">{{ session('success') }}</p>
    @endif
    @isset($rules)
        <section class="pkg-panel space-y-4">
            <h2 class="font-bold">Aturan terakhir diubah</h2>
            @forelse($rules as $item)
                <a href="{{ $item['url'] }}" class="block pkg-card break-all">{{ $item['label'] }}</a>
            @empty
                <p class="pkg-empty-state">Belum ada aturan presensi.</p>
            @endforelse
            {{ $rules->links() }}
        </section>
    @else
        <section class="pkg-panel space-y-3">
            <h2 class="font-bold">{{ $date }} · {{ $start->format('H:i') }}–{{ $end->format('H:i') }} WIB</h2>
            @if(!$available)
                <p role="alert">Sumber dibatalkan, tidak terbit atau tidak untuk Generus. Presensi ditutup.</p>
            @else
                <p>{{ $grades === null ? 'Semua Generus aktif' : implode(', ', $grades) }}</p>
                @if($stale)
                    <p role="alert">Jadwal berubah. Presensi dihentikan sampai aturan dikonfirmasi ulang. Rekap lama tetap tersimpan.</p>
                @elseif($enabled)
                    <p><strong>{{ $live ? 'Terbuka' : 'Di luar waktu presensi' }}</strong> · Buka {{ $open->format('H:i') }} · Terlambat setelah {{ $cutoff->format('H:i') }} · Tutup {{ $close->format('H:i') }} WIB</p>
                @else
                    <p>Otomatisasi belum aktif.</p>
                @endif
                <form class="space-y-4" method="post" action="{{ route('desk.attendance.save', $params) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $version }}">
                    <input type="hidden" name="enabled" value="0">
                    <label><input type="checkbox" class="pkg-check" name="enabled" value="1" @checked($enabled)> Aktifkan otomatis untuk sesi ini</label>
                    <div class="grid gap-3 md:grid-cols-3">
                        <label>Buka sebelum mulai (menit)<input class="pkg-field" type="number" min="0" max="180" required name="early" value="{{ $rule?->early ?? 0 }}"></label>
                        <label>Batas tepat waktu setelah mulai (menit)<input class="pkg-field" type="number" min="0" max="240" required name="late" value="{{ $rule?->late ?? 0 }}"></label>
                        <label>Tutup setelah selesai (menit)<input class="pkg-field" type="number" min="0" max="180" required name="after_end" value="{{ $rule?->after_end ?? 0 }}"></label>
                    </div>
                    <fieldset class="flex flex-wrap gap-4"><legend class="mb-2">Metode (pilih minimal satu)</legend>
                        @foreach($labels as $code=>$label)
                            <label><input class="pkg-check" type="checkbox" name="methods[]" value="{{ $code }}" @checked(in_array($code, $methods, true))> {{ $label }}</label>
                        @endforeach
                    </fieldset>
                    <button class="btn-primary">Simpan aturan</button>
                </form>
            @endif
        </section>
        @if($live && in_array('qr', $methods, true))
            <form class="pkg-panel space-y-3" method="post" action="{{ route('desk.attendance.capture', $params + ['method'=>'qr','version'=>$version]) }}">
                @csrf
                <label>QR Generus · gunakan pemindai eksternal<input class="pkg-field" type="password" autocomplete="off" required maxlength="512" name="qr"></label>
                <button class="btn-primary">Periksa QR</button>
            </form>
        @endif
        @if($live && in_array('face', $methods, true))
            @push('scripts')
                @vite('resources/js/face-attendance.js')
            @endpush
            <section class="pkg-panel space-y-3" data-face-scanner data-csrf-token="{{ csrf_token() }}"
                data-scan-url="{{ route('desk.attendance.capture', $params + ['method'=>'face','version'=>$version]) }}" data-model-base-path="{{ asset('vendor/human/models') }}">
                <p data-face-status role="status">Wajah harus terdaftar. Izinkan kamera dan lokasi.</p>
                <video class="w-full max-w-sm" data-face-video autoplay playsinline muted></video>
                <canvas data-face-canvas class="hidden"></canvas>
                <span data-face-phase></span> <span data-face-progress></span>
                <button class="btn-primary" type="button" data-face-action="start-scan">Pindai wajah</button>
                <button class="btn-secondary" type="button" data-face-action="stop">Batal</button>
            </section>
        @endif
        @if($students)
            <section class="pkg-panel space-y-3">
                <h2 class="font-bold">Catat manual setelah memeriksa identitas</h2>
                <form class="flex gap-2" method="get" action="{{ route('desk.attendance') }}">
                    <input type="hidden" name="source" value="{{ $source }}"><input type="hidden" name="id" value="{{ $id }}">
                    <input class="pkg-field" name="q" value="{{ $q }}" aria-label="Nama Generus" placeholder="Nama Generus"><button class="btn-secondary">Cari</button>
                </form>
                <form method="post" action="{{ route('desk.attendance.capture', $params + ['method'=>'manual','version'=>$version]) }}">
                    @csrf
                    @forelse($students as $student)
                        <div class="flex items-center justify-between gap-2 py-2"><span>{{ $student->nama }} · {{ $student->nis }}</span>
                            <button class="btn-success" name="siswa_id" value="{{ $student->id }}">Hadir</button>
                        </div>
                    @empty
                        <p class="pkg-empty-state">Tidak ada peserta yang belum tercatat untuk pencarian ini.</p>
                    @endforelse
                </form>
                {{ $students->links() }}
            </section>
        @endif
        <section class="pkg-panel space-y-3">
            <h2 class="font-bold">Rekap sesi · Tepat waktu {{ $counts['hadir'] ?? 0 }} · Terlambat {{ $counts['terlambat'] ?? 0 }}</h2>
            <p>Semua revisi. Catatan harian yang sudah ada tidak ditimpa.</p>
            <a class="btn-secondary" href="{{ route('desk.attendance', $params) }}">Muat ulang</a>
            @forelse($records as $record)
                <div class="pkg-card-soft">{{ $record->nama }} · {{ $record->status }} · {{ $labels[$record->method] }} · {{ $record->captured_at }} WIB · Revisi {{ $record->revision }}</div>
            @empty
                <p class="pkg-empty-state">Belum ada catatan.</p>
            @endforelse
            {{ $records->links() }}
        </section>
    @endisset
</div>
@endsection
