@extends('layouts.app')
@section('title', 'Pratinjau rangkaian')
@section('content')
<section class="pkg-panel p-5 space-y-4">
    <h1 class="pkg-page-heading">Pratinjau {{ count($dates) }} kegiatan · belum tersimpan</h1>
    <p>{{ $fields['type'] === 'pkg_monthly' ? 'PKG' : 'Kegiatan tambahan' }} · {{ $fields['title'] }} · {{ $fields['location'] }} · {{ $fields['start_time'] }}–{{ $fields['end_time'] }} WIB</p>
    <p>Langsung terlihat untuk {{ implode(', ', $fields['audiences']) }} · {{ $fields['grade'] ?? 'Semua kelas' }}</p>
    @if(array_intersect(['siswa','pamong'], $fields['audiences']))
        <p><strong>{{ $fields['public'] ? 'PUBLIC · akses publik untuk semua tanggal' : 'Privat' }}</strong> · Presensi {{ $fields['enabled'] ? 'aktif' : 'nonaktif' }} · {{ implode(', ', $fields['methods']) }}</p>
        <p>Buka {{ $fields['early'] }} menit sebelum mulai, batas {{ $fields['late'] }} menit setelah mulai, tutup {{ $fields['after_end'] }} menit setelah selesai.</p>
        <p>Pamong: {{ in_array('pamong', $fields['audiences']) ? ($fields['pamong_mode'] ?? 'auto') : 'none' }} · Petugas: {{ count($fields['officers'] ?? []) }}</p>
        @if(in_array('pamong', $fields['audiences']) && !empty($fields['pamong_ids']))
            <p>ID Pamong: {{ implode(', ', $fields['pamong_ids']) }}</p>
        @endif
        @foreach($fields['officers'] ?? [] as $officer=>$flags)<p>#{{ $officer }} · {{ implode(', ', $flags) }}</p>@endforeach
    @else
        <p>Tanpa presensi acara dan akses publik.</p>
    @endif
    <ol class="grid grid-cols-2 sm:grid-cols-4 gap-2">@foreach($dates as $day)<li>{{ $day }}</li>@endforeach</ol>
    <p>Setiap kegiatan dapat diubah terpisah. Jika ada duplikat, seluruh rangkaian ditolak. Pratinjau berlaku 10 menit.</p>
    <form method="post" action="{{ route('desk.calendar.create') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="preview_token" value="{{ $token }}">
        <label class="block"><input type="checkbox" name="confirm" value="1" required class="pkg-check"> Saya menyetujui semua tanggal, peserta dan hak akses di atas.</label>
        <button class="btn-primary">Simpan rangkaian</button>
        <a class="btn-secondary" href="{{ route('desk.calendar', ['date'=>$dates[0]]) }}#new-activity">Batal</a>
    </form>
</section>
@endsection
