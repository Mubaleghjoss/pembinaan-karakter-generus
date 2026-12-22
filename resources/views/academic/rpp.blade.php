@extends('layouts.app')
@section('title', 'RPP semester KBM')
@push('styles')
<style>
    #rpp { overflow-wrap:anywhere }
    #rpp summary { cursor:pointer; padding:.5rem 0 }
    #rpp label, #rpp .pkg-field { display:block; min-width:0 }
    #rpp .pkg-field { margin-top:.4rem; width:100% }
    #rpp .filters { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)) auto; align-items:end; gap:1rem }
    #rpp .actions { display:flex; flex-wrap:wrap; gap:1rem; padding:.75rem 0 }
    #rpp .target { padding:.75rem 0 }
    #rpp .target + .target { border-top:1px solid #94a3b866 }
    @media screen and (max-width:850px) {
        #rpp .filters { grid-template-columns:repeat(2,minmax(0,1fr)) }
    }
    @media screen and (max-width:540px) {
        #rpp .filters, #rpp .actions { display:grid; grid-template-columns:minmax(0,1fr); text-align:left }
        #rpp .actions button { text-align:left }
    }
    @media print {
        body *:has(#rpp), html, body { display:block!important; height:auto!important; overflow:visible!important; margin:0!important; padding:0!important; }
        body *:has(#rpp) > :not(:has(#rpp)):not(#rpp), body > :not(:has(#rpp)), #rpp .screen-only { display:none!important; }
        #rpp, #rpp * { color:black!important; background:white!important; box-shadow:none!important; }
        #rpp article { break-inside:avoid; border:1px solid #888; }
        #rpp .target { break-inside:avoid }
        #rpp h3, #rpp h4 { break-after:avoid }
    }
</style>
@endpush
@section('content')
@php
    $scope = array_filter(compact('id', 'rombel', 'grade'));
    $selection = $scope + array_filter(compact('date'));
    $draft = $plan['status'] === 'draft';
    $seen = [];
    $dateLabel = fn($day) => \Carbon\Carbon::parse($day)->locale('id')->translatedFormat('j M Y');
    $gradeLabel = fn($value) => strtoupper(str_replace('_', ' ', $value));
@endphp
<div id="rpp" class="mx-auto max-w-5xl space-y-5 text-gray-900 dark:text-gray-100">
    <header class="space-y-2">
        <h1 class="text-2xl font-bold">RPP semester {{ $plan['semester'] }} · KBM 2027</h1>
        <p>{{ $draft ? 'Draf' : 'Terbit' }} {{ substr($id, 0, 8) }} · {{ count($rows) }} sesi · {{ count($plan['gaps']) }} catatan semester</p>
        <p>{{ $date ? $dateLabel($date) : 'Seluruh semester' }} · {{ $grade ? $gradeLabel($grade) : 'Semua kelas' }} · {{ $rombel ? strtoupper($rombel) : 'Semua rombel' }}</p>
    </header>
    <div class="pkg-card space-y-3 p-4 screen-only">
        <form class="filters" action="{{ route('staff.kbm.rpp', $id) }}" method="get">
            @foreach(['date' => ['Tanggal', $dates, $date], 'grade' => ['Kelas', $grades, $grade], 'rombel' => ['Rombel', $rombels, $rombel]] as $key => [$label, $options, $current])
                <label>{{ $label }}
                    <select class="pkg-field" name="{{ $key }}">
                        <option value="">Semua</option>
                        @foreach($options as $value)
                            <option value="{{ $value }}" @selected($value === $current)>{{ $key === 'date' ? $dateLabel($value) : $gradeLabel($value) }}</option>
                        @endforeach
                    </select>
                </label>
            @endforeach
            <button class="btn-primary">Tampilkan RPP</button>
        </form>
        <details>
            <summary>Kalender semester · {{ count($calendar) }} tanggal</summary>
            <p>{{ array_sum(array_column($calendar, 'targeted')) }}/{{ array_sum(array_column($calendar, 'total')) }} sesi dengan target</p>
            <p class="my-2">Sesi siap / total sesi. <a class="underline" href="{{ route('staff.kbm.rpp', $scope) }}">Semua tanggal</a></p>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                @foreach($calendar as $day => $counts)
                    <a class="pkg-card-soft p-2 text-sm underline" href="{{ route('staff.kbm.rpp', $scope + ['date'=>$day]) }}" @if($date === $day) aria-current="date" @endif>{{ $dateLabel($day) }} · {{ $counts['ready'] }}/{{ $counts['total'] }}</a>
                @endforeach
            </div>
        </details>
        <details>
            <summary>Kelola, unduh, atau cetak RPP</summary>
            <nav class="actions">
                <a class="underline" href="{{ route('staff.kbm.rpp', $id) }}">Atur ulang pilihan</a>
                <a class="underline" href="{{ route('staff.kbm.review', $id) }}">Tinjau rencana</a>
                @if($draft)
                    <a class="underline" href="{{ route('staff.kbm.wizard') }}">Pilih materi dan durasi baru</a>
                @endif
                <a class="underline" href="{{ route('staff.kbm.rpp', $selection + ['format'=>'csv']) }}">Unduh CSV (Excel)</a>
                <button class="underline" type="button" onclick="window.print()">Cetak / PDF</button>
            </nav>
        </details>
    </div>
    <p class="text-sm">Status siap hanya menilai susunan sesi, bukan pelaksanaan atau hasil belajar. Rujukan manual berlaku untuk semua porsi target.</p>
    @forelse($rows as $row)
        @php($session = $row['session'])
        <article class="pkg-card space-y-4 p-4">
            <header class="space-y-2">
                <h2 class="text-lg font-bold">{{ $dateLabel($session['date']) }} · {{ $session['start_time'] }}–{{ $session['end_time'] }} WIB</h2>
                <p>{{ strtoupper($session['rombel']) }} · Guru: {{ $session['teacher'] ?? 'Belum tersedia' }}</p>
                <p>Ruang: {{ $session['room']['name'] ?? 'Belum tercatat' }}
                    @isset($session['room']['capacity']) · Kapasitas {{ $session['room']['capacity'] }} @endisset
                    @isset($session['headcount']) · {{ $session['headcount'] }} siswa @endisset
                </p>
                <strong class="block">{{ $row['status'] }}</strong>
                @if($row['issues'])
                    <ul class="list-inside list-disc text-sm">
                        @foreach(array_unique($row['issues']) as $issue)<li>{{ $issue }}</li>@endforeach
                    </ul>
                @endif
            </header>
            @foreach($row['blocks'] as $block)
                <section class="space-y-3 border-t pt-4">
                    <h3 class="text-lg font-bold">{{ $block['label'] }} @isset($block['minutes']) · {{ $block['minutes'] }} menit @endisset</h3>
                    @if($block['review'])
                        <p>Latihan tanpa target baru: {{ $gradeLabel(implode(', ', $block['review'])) }}</p>
                    @endif
                    @foreach(collect($block['units'])->groupBy('grade') as $class => $units)
                        <div class="pkg-card-soft p-3">
                            <h4 class="font-bold">{{ $gradeLabel($class) }}</h4>
                            @foreach($units as $unit)
                                <div class="target space-y-1">
                                    <p class="font-semibold">{{ $unit['title'] }}</p>
                                    <p>{{ $unit['unit'] }} · Porsi {{ $unit['share'] }}</p>
                                    <p class="text-sm">{{ $unit['source'] }}</p>
                                    @isset($unit['locked_from'])<p>Dikunci dari {{ $dateLabel($unit['locked_from']) }}</p>@endisset
                                    @php($canReference = isset($unit['key']) && !isset($seen[$unit['key']]))
                                    @if($session['editable'] && $format !== 'print' && (isset($unit['piece']) || $canReference))
                                        <details class="screen-only text-sm">
                                            <summary class="underline">Atur target</summary>
                                            @isset($unit['piece'])
                                                <form method="post" action="{{ route('staff.kbm.draft') }}" class="space-y-2 py-2">
                                                    @csrf
                                                    <input type="hidden" name="from_draft" value="{{ $id }}">
                                                    <input type="hidden" name="move[piece]" value="{{ $unit['piece'] }}">
                                                    <label>Tanggal untuk memindahkan atau mengunci porsi
                                                        <input class="pkg-field" type="date" name="move[date]" value="{{ $session['date'] }}">
                                                    </label>
                                                    <p>Kosongkan tanggal untuk melepas kunci.</p>
                                                    <button class="btn-secondary">Buat draf perubahan</button>
                                                </form>
                                            @endisset
                                            @if($canReference)
                                                @php($seen[$unit['key']] = true)
                                                @include('kbm.reference', ['ref'=>$unit['reference'] ?? []])
                                            @endif
                                        </details>
                                    @endif
                                </div>
                            @endforeach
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
