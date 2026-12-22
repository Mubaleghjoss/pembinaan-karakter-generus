@extends('layouts.app')
@section('title', 'RPP semester KBM')
@push('styles')
<style>
    #rpp { overflow-wrap: anywhere; }
    @media print {
        body *:has(#rpp), html, body { display:block!important; height:auto!important; overflow:visible!important; margin:0!important; padding:0!important; }
        body *:has(#rpp) > :not(:has(#rpp)):not(#rpp), body > :not(:has(#rpp)), #rpp .screen-only { display:none!important; }
        #rpp, #rpp * { color:black!important; background:white!important; box-shadow:none!important; }
        #rpp article { break-inside:avoid; border:1px solid #888; }
    }
</style>
@endpush
@section('content')
@php
    $scope = array_filter(compact('id', 'rombel', 'grade'));
    $selection = $scope + array_filter(compact('date'));
    $draft = $plan['status'] === 'draft';
    $seen = [];
@endphp
<div id="rpp" class="mx-auto max-w-6xl space-y-4 text-gray-900 dark:text-gray-100">
    <header class="space-y-2">
        <h1 class="text-2xl font-bold">RPP semester {{ $plan['semester'] }} · KBM 2027</h1>
        <p>{{ $draft ? 'Draf' : 'Terbit' }} {{ substr($id, 0, 8) }} · {{ $date ?? 'Seluruh semester' }} · {{ strtoupper(str_replace('_', ' ', $grade ?? 'Semua kelas')) }} · {{ strtoupper($rombel ?? 'Semua rombel') }} · {{ count($rows) }} sesi</p>
        <p class="text-sm">Kesiapan menilai susunan sesi pada pilihan ini, bukan bukti pelaksanaan atau ketuntasan. Rujukan manual berlaku untuk seluruh target. Catatan perencana semester: {{ count($plan['gaps']) }}.</p>
    </header>
    <div class="pkg-card space-y-3 p-4 screen-only">
        <form class="flex flex-wrap items-end gap-3" action="{{ route('staff.kbm.rpp', $id) }}" method="get">
            @foreach(['date' => ['Tanggal', $dates, $date], 'grade' => ['Kelas', $grades, $grade], 'rombel' => ['Rombel', $rombels, $rombel]] as $key => [$label, $options, $current])
                <label>{{ $label }}
                    <select class="pkg-field" name="{{ $key }}">
                        <option value="">Semua</option>
                        @foreach($options as $value)
                            <option value="{{ $value }}" @selected($value === $current)>{{ strtoupper(str_replace('_', ' ', $value)) }}</option>
                        @endforeach
                    </select>
                </label>
            @endforeach
            <button class="btn-primary">Tampilkan</button>
            <a class="underline" href="{{ route('staff.kbm.rpp', $id) }}">Atur ulang</a>
        </form>
        <nav class="flex flex-wrap items-center gap-3">
            <a class="btn-secondary" href="{{ route('staff.kbm.rpp', $selection + ['format'=>'csv']) }}">Unduh CSV (Excel)</a>
            <button class="btn-secondary" type="button" onclick="window.print()">Cetak / PDF</button>
            <a class="underline" href="{{ route('staff.kbm.review', $id) }}">Tinjau rencana dan kendala</a>
            @if($draft)
                <a class="underline" href="{{ route('staff.kbm.wizard') }}">Pilih ulang materi dan durasi di rencana baru</a>
            @endif
        </nav>
        <details>
            <summary class="cursor-pointer font-bold">Kalender semester · {{ count($calendar) }} tanggal · {{ array_sum(array_column($calendar, 'targeted')) }}/{{ array_sum(array_column($calendar, 'total')) }} sesi dengan target</summary>
            <p class="my-2">Sesi siap / jumlah sesi per tanggal untuk kelas dan rombel terpilih. <a class="underline" href="{{ route('staff.kbm.rpp', $scope) }}">Semua tanggal</a></p>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-6">
                @foreach($calendar as $day => $counts)
                    <a class="pkg-card-soft p-2 text-sm underline" href="{{ route('staff.kbm.rpp', $scope + ['date'=>$day]) }}" @if($date === $day) aria-current="date" @endif>{{ $day }} · {{ $counts['ready'] }}/{{ $counts['total'] }}</a>
                @endforeach
            </div>
        </details>
    </div>
    @forelse($rows as $row)
        @php($session = $row['session'])
        <article class="pkg-card space-y-3 p-4">
            <h2 class="text-lg font-bold">{{ $session['date'] }} · {{ $session['start_time'] }}–{{ $session['end_time'] }} WIB · {{ strtoupper($session['rombel']) }}</h2>
            <p>Guru: {{ $session['teacher'] ?? 'Belum tersedia' }} · Ruang: {{ $session['room']['name'] ?? 'Belum tercatat' }}
                @isset($session['room']['capacity']) · Kapasitas {{ $session['room']['capacity'] }} @endisset
                @isset($session['headcount']) · {{ $session['headcount'] }} siswa @endisset
            </p>
            <p><strong>{{ $row['status'] }}</strong> {{ implode(' · ', $row['issues']) }}</p>
            @foreach($row['blocks'] as $block)
                <section class="border-t pt-2">
                    <h3 class="font-bold">{{ $block['label'] }} @isset($block['minutes']) · {{ $block['minutes'] }} menit @endisset</h3>
                    @if($block['review'])
                        <p>Latihan tanpa target baru: {{ strtoupper(str_replace('_', ' ', implode(', ', $block['review']))) }}</p>
                    @endif
                    @foreach($block['units'] as $unit)
                        <div class="mt-2 space-y-1 text-sm">
                            <p><strong>{{ strtoupper(str_replace('_', ' ', $unit['grade'])) }} · {{ $unit['title'] }}</strong> — {{ $unit['unit'] }} · Porsi {{ $unit['share'] }}</p>
                            <p>{{ $unit['source'] }}</p>
                            @isset($unit['locked_from'])<p>Dikunci dari {{ $unit['locked_from'] }}</p>@endisset
                            @if($session['editable'] && $format !== 'print')
                                <div class="screen-only">
                                    @isset($unit['piece'])
                                        <details>
                                            <summary class="cursor-pointer underline">Atur distribusi materi</summary>
                                            <form method="post" action="{{ route('staff.kbm.draft') }}" class="space-y-2 py-2">
                                                @csrf
                                                <input type="hidden" name="from_draft" value="{{ $id }}">
                                                <input type="hidden" name="move[piece]" value="{{ $unit['piece'] }}">
                                                <label>Pindah atau kunci porsi (kosong untuk melepas kunci)
                                                    <input class="pkg-field" type="date" name="move[date]" value="{{ $session['date'] }}">
                                                </label>
                                                <button class="btn-secondary">Buat draf perubahan</button>
                                            </form>
                                        </details>
                                    @endisset
                                    @if(isset($unit['key']) && !isset($seen[$unit['key']]))
                                        @php($seen[$unit['key']] = true)
                                        @include('kbm.reference', ['ref'=>$unit['reference'] ?? []])
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endforeach
        </article>
    @empty
        <p class="pkg-card p-4">Tidak ada sesi untuk pilihan ini.</p>
    @endforelse
</div>
@endsection
