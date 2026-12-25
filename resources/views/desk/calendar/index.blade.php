@extends('layouts.app')
@section('title', 'Kalender kerja')
@push('styles')
<style>
.dc {display:grid; gap:1rem; min-width:0;grid-template-columns:minmax(0,1fr);overflow-wrap:anywhere}
.dc :is(section,aside,article,details){padding:1rem;min-width:0}
.dc summary,.dc h2{font-weight:700;font-size:1.05rem}.dc summary{cursor:pointer}
.dc details[open]>summary{margin-bottom:.8rem}
.dc-row{display:flex;flex-wrap:wrap;align-items:center;gap:.65rem}
.dc-stack{display:grid;grid-template-columns:minmax(0,1fr);gap:.75rem}
.dc :is(input,select,button){max-width:100%}.dc label{min-width:0}
.dc-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:.25rem;text-align:center}
.dc-day{padding:.5rem;text-align:left;min-height:6rem;border:1px solid #8885;border-radius:.65rem}
.dc-day:is(:hover,:focus,[aria-current]){outline:2px solid currentColor;outline-offset:-2px}
.dc-day small{display:block;white-space:nowrap;text-overflow:ellipsis;overflow:hidden}
.dc-day b{display:inline-block;font-size:.78rem;margin-left:.25rem;padding:.1rem .35rem;border-radius:1rem;background:#8883}
.dc-day strong{display:block;color:inherit;text-decoration:underline}.dc a:not(.dc-day,[class]){text-decoration:underline}
.dc-grid header{font-size:.8rem}.dc-split{display:grid;gap:1rem;grid-template-columns:minmax(0,1fr);align-items:start}
.dc-days{display:grid;grid-template-columns:repeat(auto-fit,minmax(5rem,1fr));gap:.5rem}
.dc aside{max-height:80vh;overflow:auto;scroll-margin-top:6rem}.dc aside article{border-top:1px solid #8885;padding:.85rem 0}
@media(min-width:1200px){.dc-split:has(aside){grid-template-columns:minmax(0,1fr) minmax(20rem,32%)}}
@media(max-width:900px){.dc-day{padding:.2rem;min-height:3.6rem;text-align:center}.dc-day small{display:none}.dc-day b{display:block;margin:0}.dc .dc-month{padding:.4rem}.dc-grid{gap:.12rem}.dc-grid header{font-size:.7rem}}
</style>
@endpush
@section('content')
<div class="dc">
    <div class="pkg-page-header">
        <div><h1 class="pkg-page-heading">Kalender kerja</h1><p class="pkg-page-subheading">{{ $first->translatedFormat('F Y') }} · WIB</p></div>
        <div class="pkg-page-actions">
            <a class="btn-secondary" href="{{ route('desk.reports', compact('month')) }}">Laporan</a>
            <a class="btn-secondary" href="{{ route('attendance-schedule.index', ['legacy'=>1]) }}">Kelola presensi lama</a>
            <a class="btn-primary" href="{{ route('desk.calendar', $context + ['date' => $date ?? (str_starts_with($today, $month) ? $today : $month.'-01')]) }}#new-activity">Tambah kegiatan</a>
        </div>
    </div>
    @if(session('success')) <p role="status">{{ session('success') }}</p> @endif
    @if(session('error')) <p role="alert">{{ session('error') }}</p> @endif
    @if(($filters['type'] ?? '') === 'legacy')
        <p>Hanya jadwal lama yang aktif ditampilkan. Untuk jadwal nonaktif, pilih Kelola presensi lama. <a href="{{ route('desk.calendar', compact('month')) }}">Tampilkan semua kegiatan</a></p>
    @endif
    <form class="pkg-filter-bar dc-row" method="get" action="{{ route('desk.calendar') }}">
        <label>Bulan <input class="pkg-field" type="month" name="month" value="{{ $month }}" required></label>
        <label>Jenis <select class="pkg-field" name="type"><option value="">Semua</option>
            @foreach($types as $key => $label)<option value="{{ $key }}" @selected(($filters['type'] ?? '') === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <label>Cari <input class="pkg-field" name="q" maxlength="80" placeholder="Guru, rombel, judul, lokasi" value="{{ $filters['q'] ?? '' }}"></label>
        <button class="btn-primary">Terapkan</button>
        <a href="{{ route('desk.calendar', compact('month')) }}">Atur ulang</a>
    </form>
    <div class="dc-split">
        <section class="pkg-panel dc-month dc-stack">
            <nav class="dc-row" aria-label="Navigasi bulan">
                <a class="btn-secondary" href="{{ route('desk.calendar', $filters + ['month' => $first->subMonth()->format('Y-m')]) }}">Sebelumnya</a>
                <a href="{{ route('desk.calendar', ['date' => $today]) }}#day">Hari ini</a>
                <a class="btn-secondary" href="{{ route('desk.calendar', $filters + ['month' => $first->addMonth()->format('Y-m')]) }}">Berikutnya</a>
            </nav>
            <div class="dc-grid">
                @foreach(['Sen','Sel','Rab','Kam','Jum','Sab','Min'] as $label)<header>{{ $label }}</header>@endforeach
                @for($i=1; $i<$first->dayOfWeekIso; $i++)<span></span>@endfor
                @foreach($days as $day => $items)
                    <a href="{{ route('desk.calendar', $context + ['date' => $day]) }}#day" class="dc-day" @if($day === $date) aria-current="date" @endif aria-label="{{ $day }}, {{ $items->count() }} agenda">
                        @if($today === $day)<strong>{{ (int)substr($day,-2) }}</strong>@else{{ (int)substr($day,-2) }}@endif
                        @if($items->isNotEmpty())<b>{{ $items->count() }}</b>@endif
                        @foreach($items->take(3) as $event)<small title="{{ $event['title'] }}">{{ $event['declined'] ? '! ' : '' }}{{ !empty($event['row']['cancelled']) ? 'Batal · ' : '' }}{{ $event['time'] }} {{ $event['title'] }}</small>@endforeach
                    </a>
                @endforeach
            </div>
            <p class="pkg-page-subheading">Pilih tanggal untuk melihat rincian. Angka dalam lingkaran menunjukkan jumlah agenda. Tanda ! berarti guru berhalangan.</p>
        </section>
        @if($date) @include('desk.calendar.day') @endif
    </div>
    @include('desk.calendar.planner')
    @if($plan) @include('desk.calendar.preview') @endif
</div>
@endsection
