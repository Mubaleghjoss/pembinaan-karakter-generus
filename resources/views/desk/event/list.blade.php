@extends('layouts.app')
@section('title', 'Petugas acara')
@section('content')
<div class="space-y-5">
    <header class="pkg-page-header">
        <div><h1 class="pkg-page-heading">Petugas acara</h1>
            <p class="pkg-page-subheading">Hanya kegiatan dengan akses Anda. Waktu dalam WIB.</p></div>
        @if(auth()->user()->isAdmin() && Route::has('desk.attendance'))
            <a class="btn-secondary" href="{{ route('desk.attendance') }}">Atur presensi</a>
        @endif
    </header>
    <form class="pkg-filter-bar flex flex-wrap gap-3 items-end" method="get">
        <label>Tanggal<input type="date" class="pkg-field" name="date" value="{{ $date }}" required></label>
        <button class="btn-primary">Tampilkan</button>
        <a class="btn-secondary" href="{{ route('desk.events') }}">Hari ini</a>
    </form>
    <section class="pkg-card-soft">
        <h2 class="font-bold">Hadir unik {{ $date === $today ? 'hari ini' : $date }}</h2>
        <p>{{ $students }} Generus · {{ $mentors }} Pamong</p>
        <p class="text-sm">Termasuk terlambat. Satu orang dihitung sekali per kelompok di seluruh acara berikut.</p>
    </section>
    <div class="desk-columns">
        @forelse($items as $item)
            <a class="pkg-card desk-link" href="{{ route('desk.event', $item['params']) }}">
                <strong>{{ $item['start'] }} · {{ $item['title'] }}</strong><span>{{ $item['state'] }}</span>
            </a>
        @empty
            <p class="pkg-empty-state">Tidak ada acara yang ditugaskan pada tanggal ini.</p>
        @endforelse
    </div>
</div>
@endsection
