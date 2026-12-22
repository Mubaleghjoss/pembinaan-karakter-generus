@extends('layouts.app')
@section('title', 'Dashboard Akademik')

@section('content')
@php
    $monitor = isset($academicItems['academic_monitor']) ? route('academic.monitor', ['month' => $month]) : null;
    $schedule = route('staff.kbm.index', ['month' => $month]);
    $card = 'block rounded-xl border border-gray-200 bg-white p-4 hover:border-blue-500 dark:border-gray-700 dark:bg-gray-800 dark:hover:border-blue-400';
    $link = 'font-medium text-blue-700 hover:underline dark:text-blue-300';
@endphp
<div class="mx-auto max-w-6xl space-y-8 text-gray-900 dark:text-gray-100">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">Dashboard Akademik</h1>
        <a class="btn-primary" href="{{ route('staff.kbm.wizard') }}">Susun draf KBM 2027</a>
    </header>
    <form method="get" action="{{ route('academic.dashboard') }}" class="flex flex-wrap items-end gap-3">
        @if($drafts->isNotEmpty())
            <label class="min-w-0 text-sm">Draf saya · terbaru di atas
                <select name="draft" class="mt-1 block w-full rounded-lg border-gray-300 dark:bg-gray-800">
                    @foreach($drafts as $option)
                        <option value="{{ $option->id }}" @selected($option->id === $id)>{{ $option->created_at }} · {{ substr($option->id, 0, 8) }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label class="text-sm">Bulan jadwal terbit
            <input type="month" name="month" min="2027-01" max="2027-12" required value="{{ $month }}" class="mt-1 block rounded-lg border-gray-300 dark:bg-gray-800">
        </label>
        <button type="submit" class="btn-primary">Tampilkan</button>
    </form>

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">Perencanaan · draf terpilih</h2>
        @if(! $id)
            <p>Belum ada draf pribadi yang belum terbit. <a class="{{ $link }}" href="{{ route('staff.kbm.wizard') }}">Buat draf pertama</a></p>
        @elseif(! $draft)
            <p>Format draf lama tidak dapat diringkas. Susun draf baru untuk menghitung indikator.</p>
        @else
            @php
                $review = route('staff.kbm.review', ['id' => $id]);
                $balance = Route::has('staff.kbm.balance') ? route('staff.kbm.balance', ['id' => $id]) : null;
                $rpp = Route::has('staff.kbm.rpp') ? route('staff.kbm.rpp', ['id' => $id]) : null;
            @endphp
            <p class="text-sm">Seluruh periode satu draf, bukan jadwal terbit. Jumlah target tidak menunjukkan RPP sudah lengkap.</p>
            @if(! $draft['sessions'])
                <p>Belum ada sesi dalam draf ini.</p>
            @elseif($draft['legacy'])
                <p>{{ $draft['legacy'] }} sesi format lama memiliki data terbatas. Periksa profil guru, durasi dan target sebelum menerbitkan.</p>
            @endif
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
                @foreach([
                    ['Sesi draf', $draft['sessions'], $review],
                    ['Kendala', $draft['gaps'], $review],
                    ['Profil guru terpasang', $draft['teachers'], $balance],
                    ['Sesi tanpa guru', $draft['vacant'], $review.'#plotting'],
                    ['Sesi dengan target', $draft['withTargets'], $rpp],
                ] as [$label, $value, $url])
                    <a class="{{ $card }}" href="{{ $url ?? $review }}"><span class="block text-2xl font-bold">{{ $value }}</span>{{ $label }} →</a>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-4">
                <a class="{{ $link }}" href="{{ $review }}">Tinjau draf</a>
                @if($balance)
                    <a class="{{ $link }}" href="{{ $balance }}">Beban mengajar guru</a>
                @endif
                @if($rpp)
                    <a class="{{ $link }}" href="{{ $rpp }}">RPP draf</a>
                @endif
            </div>
        @endif
    </section>

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">Jadwal terbit · {{ $month }}</h2>
        <p class="text-sm">Semua jadwal terbit pada bulan ini, terpisah dari draf. Jurnal dihitung per sesi, termasuk jadwal mendatang dalam penyebut.</p>
        <div class="grid gap-3 sm:grid-cols-3">
            <a class="{{ $card }}" href="{{ $schedule }}"><strong class="block text-2xl">{{ $live['sessions'] }}</strong>Sesi terjadwal →</a>
            <a class="{{ $card }}" href="{{ $monitor ?? $schedule }}"><strong class="block text-2xl">{{ $live['linked'] ? $live['journals'].' / '.$live['linked'] : '—' }}</strong>Sesi KBM dengan jurnal guru →</a>
            <a class="{{ $card }}" href="{{ $schedule }}"><strong class="block text-2xl">{{ $live['legacy'] }}</strong>Sesi lama tanpa rincian menit →</a>
        </div>
        @if(! $live['sessions'])
            <p>Belum ada jadwal terbit pada bulan ini.</p>
        @elseif($live['legacy'])
            <p>Sesi lama tanpa tautan KBM tidak dihitung dalam cakupan jurnal. Rincian per pos tidak tersedia tanpa data menit.</p>
        @endif
        <div class="flex flex-wrap gap-4">
            @if($monitor)
                <a class="{{ $link }}" href="{{ $monitor }}">Monitoring &amp; ekspor laporan</a>
            @endif
            @isset($academicItems['substitutions'])
                <a class="{{ $link }}" href="{{ route('academic.substitutions') }}">Persetujuan guru pengganti</a>
            @endisset
            <a class="{{ $link }}" href="{{ route('staff.kbm.report', ['period' => 'month', 'date' => $month.'-01']) }}">Rekap perkembangan</a>
        </div>
    </section>
    <section class="space-y-3">
        <h2 class="text-lg font-semibold">Pengelolaan akademik</h2>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach(['teacher_planning', 'admin_accounts', 'curriculum', 'materials', 'teacher_materials', 'rpp_journals', 'kbm_attendance'] as $key)
                <a href="{{ $academicItems[$key]['url'] }}" class="{{ $card }}">{{ $academicItems[$key]['label'] }} →</a>
            @endforeach
            <a href="{{ route('presensi.index') }}" class="{{ $card }}">Presensi siswa →</a>
            <a href="{{ route('attendance-schedule.index') }}" class="{{ $card }}">Jadwal presensi →</a>
        </div>
    </section>
</div>
@endsection
