@extends('layouts.app')
@section('title', 'Monitoring Akademik')
@push('styles')
<style>
    #academic-monitor th, #academic-monitor td { padding:.6rem; text-align:left; vertical-align:top; border-bottom:1px solid #94a3b866; white-space:pre-line; overflow-wrap:anywhere }
    #academic-monitor a:not(.btn-secondary) { text-decoration:underline; text-underline-offset:3px }
    #academic-monitor section { scroll-margin-top:6rem }
    #academic-monitor summary { cursor:pointer; padding:.5rem 0 }
    #academic-monitor .exports { display:flex; flex-wrap:wrap; gap:1rem; padding:.75rem 0 }
    #academic-monitor .pkg-cards-mobile { overflow-wrap:anywhere }
    #academic-monitor .pkg-cards-mobile dd { white-space:pre-line }
    @media screen and (max-width:640px) {
        #academic-monitor form, #academic-monitor .exports { display:grid; grid-template-columns:minmax(0,1fr) }
        #academic-monitor nav { display:grid; grid-template-columns:1fr 1fr }
    }
    @media screen { #academic-monitor .print-note { display:none } }
    @media print {
        @page { size:landscape; margin:10mm }
        body *:has(#academic-monitor), html, body { display:block !important; margin:0 !important; padding:0 !important; height:auto !important; overflow:visible !important; width:100% !important }
        body *:not(:has(#academic-monitor)):not(#academic-monitor):not(#academic-monitor *), #academic-monitor .controls { display:none !important }
        #academic-monitor, #academic-monitor * { background:white !important; color:black !important; overflow:visible !important; box-shadow:none !important; font-size:9pt; line-height:1.35 }
        #academic-monitor .pkg-cards-mobile { display:none !important }
        #academic-monitor .pkg-table-desktop { display:block !important }
        #academic-monitor table { min-width:0 !important; table-layout:fixed }
        #academic-monitor tr { break-inside:avoid }
        #academic-monitor h2 { break-after:avoid }
    }
</style>
@endpush
@section('content')
@php
    $formatCell = fn($key, $first, $cell) => $first && in_array($key, ['sessions', 'attendance'], true)
        ? \Carbon\Carbon::parse(substr($cell, 0, 10))->locale('id')->translatedFormat('j M Y').substr($cell, 10)
        : $cell;
    $notes = [
        'sessions'=>'Jurnal menunjukkan status sesi. Persentase berlaku per kelas dan pos. Tanda — berarti data belum ada. Latihan boleh tanpa target baru. Saran tidak mengubah jadwal.',
        'teachers'=>'Semua peran dihitung kecuali tugas yang ditolak. Waktu bersamaan dihitung sekali. Menit aktual dihitung dari presensi masuk dan keluar dalam sesi, bukan lama mengajar. Tanda — bukan berarti absen.',
        'progress'=>'Setiap pasangan siswa aktif dan kompetensi dihitung sekali untuk sesi yang selesai. Nilai mengikuti perubahan terakhir bulan ini, termasuk penghapusan. Rerata memakai nilai yang ada. Tenggat mengikuti rekap KBM.',
        'attendance'=>'Presensi dihitung per hari terjadwal sampai hari ini, bukan per sesi. Data mencakup catatan yang belum diverifikasi dan memakai kelas siswa aktif saat ini.',
    ];
@endphp
<div id="academic-monitor" class="space-y-6 text-gray-900 dark:text-gray-100">
    <header>
        <h1 class="text-2xl font-bold">Monitoring akademik · {{ \Carbon\Carbon::parse($month.'-01')->locale('id')->translatedFormat('F Y') }}</h1>
        <p class="text-sm">Jadwal terbit · {{ \Carbon\Carbon::parse($asOf)->locale('id')->translatedFormat('j F Y, H:i') }} WIB</p>
    </header>
    <form class="controls flex flex-wrap items-end gap-3" action="{{ route('academic.monitor') }}" method="get">
        <label class="grid gap-2">Bulan laporan
            <input class="pkg-field" type="month" required name="month" min="2027-01" max="2027-12" value="{{ $month }}">
        </label>
        <button class="btn-primary">Tampilkan laporan</button>
    </form>
    <details class="controls">
        <summary>Unduh atau cetak laporan</summary>
        <div class="exports">
            <a href="{{ route('academic.monitor', ['month'=>$month, 'format'=>'csv']) }}">Unduh CSV (Excel)</a>
            <button class="underline" type="button" id="monitor-print">Cetak / Simpan PDF</button>
        </div>
    </details>
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        @foreach(['Sesi'=>$counts['sessions'], 'Jurnal / sesi KBM'=>$counts['journals'].' / '.$counts['linked'], 'Jurnal terlambat'=>$counts['late'], 'Cek sisa materi'=>$counts['carry'], 'Target belum dipetakan'=>$counts['missing']] as $label=>$value)
            <div class="pkg-card p-3"><strong class="block text-xl">{{ $value }}</strong>{{ $label }}</div>
        @endforeach
    </div>
    <nav class="controls flex flex-wrap gap-4" aria-label="Laporan">
        @foreach($tables as $key=>$table)
            <a href="#monitor-{{ $key }}">{{ $table[0] }}</a>
        @endforeach
    </nav>
    @foreach($tables as $key=>[$title, $head, $rows])
        <section class="pkg-card space-y-3 p-4" id="monitor-{{ $key }}">
            <div class="flex flex-wrap justify-between gap-2">
                <h2 class="text-lg font-bold">{{ $title }}</h2>
                <a class="controls" href="{{ match ($key) {
                    'sessions'=>route('staff.kbm.index', ['month'=>$month]), 'teachers'=>route('staff.kbm.attendance'),
                    'progress'=>route('staff.kbm.report', $filters), 'attendance'=>route('presensi.index'),
                } }}">Buka rincian →</a>
            </div>
            <details class="controls text-sm">
                <summary>Cara membaca tabel</summary>
                <p>{{ $notes[$key] }}</p>
            </details>
            <p class="print-note">{{ $notes[$key] }}</p>
            @if($rows)
                <ul class="pkg-cards-mobile space-y-3 text-sm" role="list">
                    @foreach($rows as $row)
                        <li class="pkg-card-soft p-3">
                            <dl>
                                @foreach($row['cells'] as $cell)
                                    @php($cell = $formatCell($key, $loop->first, $cell))
                                    <div class="py-2 {{ $loop->first ? '' : 'border-t' }}">
                                        <dt class="font-semibold">{{ $head[$loop->index] }}</dt>
                                        <dd>@if($loop->first && isset($row['url']))<a class="block py-3" href="{{ $row['url'] }}">{{ $cell }}</a>@else{{ $cell }}@endif</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </li>
                    @endforeach
                </ul>
                <div class="pkg-table-desktop overflow-x-auto" tabindex="0" role="region" aria-label="{{ $title }}">
                    <table class="w-full text-sm" style="min-width:{{ count($head) * 8 }}rem">
                        <thead><tr>@foreach($head as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach($rows as $row)
                                <tr>
                                    @foreach($row['cells'] as $cell)
                                        @php($cell = $formatCell($key, $loop->first, $cell))
                                        <td>@if($loop->first && isset($row['url']))<a href="{{ $row['url'] }}">{{ $cell }}</a>@else{{ $cell }}@endif</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p>Belum ada data untuk bulan ini.</p>
            @endif
        </section>
    @endforeach
</div>
<script>document.getElementById('monitor-print').addEventListener('click', () => window.print());</script>
@endsection
