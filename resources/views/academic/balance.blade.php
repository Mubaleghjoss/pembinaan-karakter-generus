@extends('layouts.app')
@section('title', 'Pemerataan beban KBM')
@push('styles')
<style>
    #balance summary { cursor:pointer; padding:.5rem 0 }
    #balance #matrix { scroll-margin-top:6rem }
    #balance th, #balance td { padding:.75rem }
    #balance .pkg-cards-mobile { overflow-wrap:anywhere }
    @media print {
        #balance .pkg-cards-mobile { display:none !important }
        #balance .pkg-table-desktop { display:block !important }
    }
    @media (max-width:640px) {
        #balance form, #balance header { display:grid; grid-template-columns:minmax(0,1fr) }
        #balance th, #balance td { padding:.5rem }
    }
</style>
@endpush
@section('content')
@php
    $review = route('staff.kbm.review', $id);
    $load = fn($values, $period) => $period === 'total' ? array_sum($values) : ($values[$period] ?? 0);
    $monthName = fn($value) => \Carbon\Carbon::parse($value.'-01')->locale('id')->translatedFormat('F');
@endphp
<div id="balance" class="mx-auto max-w-6xl space-y-5 text-gray-900 dark:text-gray-100">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">Pemerataan beban KBM</h1>
        <a class="underline" href="{{ $review }}#plotting">Kembali ke penugasan guru</a>
    </header>
    @isset($problem)
        <p class="pkg-card p-4" role="alert">{{ $problem }} <a class="underline" href="{{ $review }}">Periksa rencana</a></p>
    @else
        <section class="pkg-card space-y-3 p-4">
            <p>Draf {{ substr($id, 0, 8) }} · Semester {{ $semester }} · 2027 · {{ $gaps }} catatan</p>
            <form method="get" action="{{ route('staff.kbm.balance', $id) }}" class="flex flex-wrap items-end gap-3">
                <label class="grid gap-2">Periode simulasi
                    <select name="month" class="pkg-field">
                        <option value="">Seluruh semester</option>
                        @foreach($months as $option)
                            <option value="{{ $option }}" @selected($option === $month)>{{ $monthName($option) }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="{{ $changed ? 'btn-secondary' : 'btn-primary' }}">Simulasikan</button>
            </form>
            <h2 class="text-lg font-bold">{{ $month ? $monthName($month) : 'Seluruh semester' }} · {{ $changed }} penggantian</h2>
            <p>Bandingkan beban awal → usulan. <a href="#matrix" class="underline">Cek guru per tanggal</a></p>
            <details>
                <summary>Cara menghitung beban</summary>
                <p>Simulasi meratakan beban bulan atau semester tanpa memperbesar selisih lainnya. Sesi tetap, kunci lama, dan sesi kosong tidak berubah.</p>
                <p class="mt-2">Hitungan mencakup draf dan tugas terjadwal, termasuk cadangan. Tugas yang ditolak tidak dihitung. Sesi tertaut hanya dihitung sekali.</p>
            </details>
        </section>
        <section class="pkg-card space-y-3 p-4">
            <h2 class="font-bold">Beban guru per bulan</h2>
            <div class="pkg-cards-mobile space-y-3 text-sm">
                <nav class="flex flex-wrap gap-2" aria-label="Simulasi per bulan">
                    @foreach($months as $m)
                        <a class="p-3 underline" href="{{ route('staff.kbm.balance', ['id'=>$id, 'month'=>$m]) }}">{{ $monthName($m) }}</a>
                    @endforeach
                </nav>
                @forelse($counts as $teacher)
                    <article class="pkg-card-soft space-y-2 p-3">
                        <h3 class="font-bold">{{ $teacher['name'] }} ({{ $teacher['code'] }})</h3>
                        <p>Batas/bulan: {{ $teacher['limit'] ?: 'bebas' }}</p>
                        <dl>
                            @foreach([...$months, 'total'] as $m)
                                @php($a = $load($teacher['before'], $m))
                                @php($b = $load($teacher['after'], $m))
                                <div class="flex flex-wrap justify-between gap-2 border-t py-2">
                                    <dt>{{ $m === 'total' ? 'Semester' : $monthName($m) }}</dt>
                                    <dd>{{ $a }} @if($a !== $b)<strong class="text-blue-700 dark:text-blue-300"><span aria-hidden="true">→</span> <span class="sr-only">Usulan:</span> {{ $b }}</strong>@endif</dd>
                                </div>
                            @endforeach
                        </dl>
                    </article>
                @empty
                    <p>Belum ada guru utama tersedia.</p>
                @endforelse
            </div>
            <div class="pkg-table-desktop overflow-auto" tabindex="0" role="region" aria-label="Beban guru">

                <table class="w-full whitespace-nowrap text-left text-sm">
                    <thead><tr><th class="p-2">Guru · batas/bulan</th>
                        @foreach($months as $m)<th class="p-2"><a class="underline" href="{{ route('staff.kbm.balance', ['id'=>$id, 'month'=>$m]) }}">{{ $monthName($m) }}</a></th>@endforeach
                        <th class="p-2">Semester</th></tr></thead>
                    <tbody>
                    @forelse($counts as $teacher)
                        <tr class="border-t"><th scope="row" class="p-2">{{ $teacher['name'] }} ({{ $teacher['code'] }}) · {{ $teacher['limit'] ?: 'bebas' }}</th>
                            @foreach([...$months, 'total'] as $m)
                                @php($a = $load($teacher['before'], $m))
                                @php($b = $load($teacher['after'], $m))
                                <td class="p-2">{{ $a }} @if($a !== $b)<strong class="text-blue-700 dark:text-blue-300">→ {{ $b }}</strong>@endif</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="8" class="p-2">Belum ada guru utama tersedia.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @if($changed)
                <form class="space-y-3" method="post" autocomplete="off" action="{{ route('staff.kbm.balance.apply', $id) }}">
                    @csrf
                    <input type="hidden" name="simulation" value="{{ $token }}">
                    <input type="hidden" name="month" value="{{ $month }}">
                    <label class="flex items-start gap-2">
                        <input class="pkg-check" type="checkbox" name="confirm" value="1" required>
                        <span>Kunci {{ $pinned }} tugas, termasuk {{ $pinned - $changed }} yang tetap.</span>
                    </label>
                    <p>Draf lama tetap ada. Jadwal belum diterbitkan.</p>
                    <button class="btn-primary">Terapkan sebagai draf baru</button>
                </form>
            @else
                <p>Tidak ada penggantian yang aman untuk periode ini.</p>
            @endif
        </section>
        <section id="matrix" class="pkg-card space-y-3 p-4">
            <h2 class="font-bold">Guru per tanggal dan rombel</h2>
            <p>Pilih sesi untuk mengatur tugas di draf asal.</p>
            <div class="pkg-cards-mobile space-y-3 text-sm">
                @forelse($matrix as $date => $columns)
                    <article class="space-y-2 rounded-lg border p-3">
                        <h3 class="font-bold">{{ \Carbon\Carbon::parse($date)->locale('id')->translatedFormat('D, j M') }}</h3>
                        @foreach(array_keys($groups) as $group)
                            <h4 class="font-semibold">{{ strtoupper($group) }}</h4>
                            @forelse($columns[$group] ?? [] as $cell)
                                <a href="{{ $review }}#slot-{{ $cell['slot'] }}" class="block rounded-lg p-3 {{ $cell['next'] !== null ? 'bg-blue-50 dark:bg-blue-900' : 'pkg-card-soft' }}">
                                    <span class="sr-only">{{ $date }} · {{ strtoupper($group) }} · </span>
                                    <span class="underline">{{ $cell['time'] }} · {{ $cell['teacher'] ?? 'Tanpa guru' }}</span>
                                    @if($cell['next'] !== null)<strong class="block">Usulan: {{ $cell['next'] }}</strong>@endif
                                    <span class="block">{{ $cell['label'] }}{{ $cell['pin'] ? ' · Dikunci' : '' }}</span>
                                </a>
                            @empty
                                <p>Tidak ada sesi.</p>
                            @endforelse
                        @endforeach
                    </article>
                @empty
                    <p>Belum ada sesi.</p>
                @endforelse
            </div>
            <div class="pkg-table-desktop max-h-96 overflow-auto" tabindex="0" role="region" aria-label="Matriks sesi">
                <table class="w-full text-left text-sm">
                    <thead class="sticky top-0 bg-white dark:bg-gray-800"><tr><th class="p-2">Tanggal</th>
                        @foreach(array_keys($groups) as $group)<th class="p-2">{{ strtoupper($group) }}</th>@endforeach
                    </tr></thead>
                    <tbody>
                    @foreach($matrix as $date => $columns)
                        <tr class="border-t align-top"><th class="whitespace-nowrap p-2" scope="row">{{ \Carbon\Carbon::parse($date)->locale('id')->translatedFormat('D, j M') }}</th>
                        @foreach(array_keys($groups) as $group)
                            <td class="min-w-40 space-y-2 p-2">
                                @forelse($columns[$group] ?? [] as $cell)
                                    <a href="{{ $review }}#slot-{{ $cell['slot'] }}" class="block rounded-lg p-2 hover:underline {{ $cell['next'] !== null ? 'bg-blue-50 dark:bg-blue-900' : 'pkg-card-soft' }}">
                                        {{ $cell['time'] }} · {{ $cell['teacher'] ?? 'Tanpa guru' }}
                                        @if($cell['next'] !== null)<strong>→ {{ $cell['next'] }}</strong>@endif
                                        <small class="block">{{ $cell['label'] }}{{ $cell['pin'] ? ' → Dikunci' : '' }}</small>
                                    </a>
                                @empty — @endforelse
                            </td>
                        @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endisset
</div>
@endsection
