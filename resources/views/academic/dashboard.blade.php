@extends('layouts.app')
@section('title', 'Dashboard Akademik')
@push('styles')
<style>
    #academic-home summary { cursor:pointer; font-weight:600; padding:.5rem 0 }
    #academic-home .steps { display:flex; flex-wrap:wrap; gap:.5rem 1rem }
    #academic-home .steps li:not(:last-child)::after { content:' →'; margin-left:.5rem }
    #academic-home .links { display:flex; flex-wrap:wrap; gap:1rem; margin:.75rem 0 }
    #academic-home .links a { text-decoration:underline; text-underline-offset:3px }
    #academic-home label { display:grid; gap:.4rem; min-width:0 }
    @media (max-width:640px) {
        #academic-home .steps { display:grid; list-style:decimal inside }
        #academic-home .steps li:not(:last-child)::after { content:none }
        #academic-home form, #academic-home .links { display:grid; grid-template-columns:minmax(0,1fr) }
    }
</style>
@endpush
@section('content')
@php
    $hasDraft = $id && $draft;
    $review = $hasDraft ? route('staff.kbm.review', ['id'=>$id]) : null;
    $wizard = route('staff.kbm.wizard');
    $needsTeacher = $hasDraft && $draft['vacant'];
    $monthLabel = \Carbon\Carbon::parse($month.'-01')->locale('id')->translatedFormat('F Y');
@endphp
<div id="academic-home" class="mx-auto max-w-4xl space-y-5 text-gray-900 dark:text-gray-100">
    <h1 class="text-2xl font-bold">Dashboard Akademik</h1>
    <section class="pkg-card space-y-4 p-5">
        <h2 class="text-lg font-bold">Susun KBM 2027</h2>
        <ol class="steps">
            <li>Kelas &amp; ruang</li><li>Jadwal</li><li>Guru</li><li>RPP</li><li>Tinjau draf</li>
        </ol>
        @if(!$id)
            <p>Belum ada draf pribadi. Mulai dengan menyiapkan kelas dan ruang.</p>
        @elseif(!$draft)
            <p>Draf lama ini tidak bisa diringkas. Buat draf baru.</p>
        @else
            <p>Draf {{ substr($id, 0, 8) }} · {{ $draft['sessions'] }} sesi · {{ $draft['gaps'] }} kendala</p>
            @if(!$draft['sessions'])
                <p>Belum ada sesi dalam draf ini.</p>
            @elseif($needsTeacher)
                <p><strong>{{ $draft['vacant'] }} sesi tanpa guru.</strong> Pilih guru sebelum meninjau RPP.</p>
            @endif
            @if($draft['legacy'])
                <p>{{ $draft['legacy'] }} sesi format lama. Cek guru, durasi, dan target.</p>
            @endif
        @endif
        <div>
            <a class="btn-primary" href="{{ $needsTeacher ? $review.'#plotting' : ($review ?? $wizard) }}">{{ $needsTeacher ? 'Pilih guru' : ($hasDraft ? 'Tinjau draf' : 'Buat draf KBM') }}</a>
        </div>
        @if($drafts->isNotEmpty())
            <details>
                <summary>Pilihan draf</summary>
                <form method="get" action="{{ route('academic.dashboard') }}" class="flex flex-wrap items-end gap-3 py-3">
                    <input type="hidden" name="month" value="{{ $month }}">
                    <label>Draf saya
                        <select name="draft" class="pkg-field w-full">
                            @foreach($drafts as $option)
                                <option value="{{ $option->id }}" @selected($option->id === $id)>{{ $option->created_at ? \Carbon\Carbon::parse($option->created_at)->locale('id')->translatedFormat('j M Y, H:i') : 'Tanpa tanggal' }} · {{ substr($option->id, 0, 8) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="btn-secondary">Buka draf</button>
                </form>
                @if($hasDraft)
                    <p>{{ $draft['teachers'] }} profil guru · {{ $draft['vacant'] }} sesi tanpa guru · {{ $draft['withTargets'] }} sesi dengan target</p>
                    <p class="text-sm">Cek kelengkapan RPP meski target sudah ada.</p>
                    <div class="links">
                        @if(!$needsTeacher)<a href="{{ $review }}#plotting">Atur guru</a>@endif
                        @if(Route::has('staff.kbm.balance'))<a href="{{ route('staff.kbm.balance', ['id'=>$id]) }}">Beban guru</a>@endif
                        @if(Route::has('staff.kbm.rpp'))<a href="{{ route('staff.kbm.rpp', ['id'=>$id]) }}">Periksa RPP</a>@endif
                        @if($needsTeacher)<a href="{{ $review }}">Tinjau draf</a>@endif
                        <a href="{{ $wizard }}">Buat draf baru</a>
                    </div>
                @endif
            </details>
        @endif
    </section>
    <section class="pkg-card space-y-3 p-5">
        <h2 class="text-lg font-bold">Jadwal terbit · {{ $monthLabel }}</h2>
        @if($live['sessions'])
            <p>{{ $live['sessions'] }} sesi · Jurnal guru: {{ $live['linked'] ? $live['journals'].' / '.$live['linked'] : '—' }} sesi KBM</p>
        @else
            <p>Belum ada jadwal terbit bulan ini.</p>
        @endif
        <details>
            <summary>Jadwal dan laporan</summary>
            <form method="get" action="{{ route('academic.dashboard') }}" class="flex flex-wrap items-end gap-3 py-3">
                @if($id)<input type="hidden" name="draft" value="{{ $id }}">@endif
                <label>Bulan jadwal
                    <input type="month" class="pkg-field" name="month" min="2027-01" max="2027-12" required value="{{ $month }}">
                </label>
                <button class="btn-secondary">Ganti bulan</button>
            </form>
            <p class="text-sm">Jurnal dihitung per sesi KBM, termasuk sesi mendatang. Sesi tanpa tautan KBM tidak dihitung.</p>
            <p class="text-sm">{{ $live['legacy'] }} sesi lama tanpa rincian menit per pos.</p>
            <div class="links">
                <a href="{{ route('staff.kbm.index', ['month'=>$month]) }}">Buka jadwal</a>
                @isset($academicItems['academic_monitor'])<a href="{{ route('academic.monitor', ['month'=>$month]) }}">Pantau dan ekspor</a>@endisset
                <a href="{{ route('staff.kbm.report', ['period'=>'month', 'date'=>$month.'-01']) }}">Rekap perkembangan</a>
            </div>
        </details>
    </section>
    <details class="pkg-card p-5">
        <summary>Data pendukung dan presensi</summary>
        @foreach(['Guru dan akun'=>['teacher_planning','substitutions','admin_accounts'], 'Materi dan jurnal'=>['curriculum','materials','teacher_materials','rpp_journals'], 'Presensi'=>['kbm_attendance']] as $title=>$keys)
            <h2 class="mt-4 font-semibold">{{ $title }}</h2>
            <div class="links">
                @foreach($keys as $key)
                    @isset($academicItems[$key])<a href="{{ $academicItems[$key]['url'] }}">{{ $academicItems[$key]['label'] }}</a>@endisset
                @endforeach
                @if($loop->last)
                    <a href="{{ route('presensi.index') }}">Presensi siswa</a>
                    <a href="{{ route('attendance-schedule.index') }}">Jadwal presensi</a>
                @endif
            </div>
        @endforeach
    </details>
</div>
@endsection
