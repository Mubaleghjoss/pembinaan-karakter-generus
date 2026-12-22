@extends('layouts.app')
@section('title', 'Monitoring Akademik')
@push('styles')
<style>
    #academic-monitor th, #academic-monitor td { padding:.6rem; text-align:left; vertical-align:top; border-bottom:1px solid #94a3b866; white-space:pre-line; overflow-wrap:anywhere }
    #academic-monitor a:not(.btn-secondary) { text-decoration:underline; text-underline-offset:3px }
    #academic-monitor section { scroll-margin-top:6rem }
    @media print {
        @page { size:landscape; margin:10mm }
        body *:has(#academic-monitor), html, body { display:block !important; margin:0 !important; padding:0 !important; height:auto !important; overflow:visible !important; width:100% !important }
        body *:not(:has(#academic-monitor)):not(#academic-monitor):not(#academic-monitor *), #academic-monitor .controls { display:none !important }
        #academic-monitor, #academic-monitor * { background:white !important; color:black !important; overflow:visible !important; box-shadow:none !important; font-size:9pt; line-height:1.35 }
        #academic-monitor table { min-width:0 !important; table-layout:fixed }
        #academic-monitor tr { break-inside:avoid }
        #academic-monitor h2 { break-after:avoid }
    }
</style>
@endpush
@section('content')
@php
    $notes = [
        'sessions'=>'Jurnal guru menunjukkan status sesi, bukan capaian tiap target. Persentase dilaporkan per kelas dan pos. — berarti tidak tersedia. Latihan tanpa target baru bisa disengaja. Saran tidak mengubah jadwal.',
        'teachers'=>'Semua peran selain penugasan yang ditolak. Interval tumpang tindih dihitung sekali per guru. Aktual hanya dari presensi masuk–keluar lengkap dalam batas sesi penugasan, bukan bukti durasi mengajar. — bukan berarti absen.',
        'progress'=>'Sasaran = pasangan siswa aktif dan kompetensi unik pada sesi berakhir. Nilai terakhir dalam bulan ini, termasuk penghapusan. Rerata hanya dari nilai tersedia. Tenggat tindak lanjut mengikuti rekap KBM.',
        'attendance'=>'Satu catatan per siswa aktif per tanggal kelas terjadwal hingga hari ini, termasuk yang belum diverifikasi. Bukan bukti kehadiran tiap sesi. Kelas memakai data siswa saat ini.',
    ];
@endphp
<div id="academic-monitor" class="space-y-6 text-gray-900 dark:text-gray-100">
    <header>
        <h1 class="text-2xl font-bold">Monitoring akademik · {{ $month }}</h1>
        <p class="text-sm">Jadwal terbit · Data per {{ $asOf }} WIB</p>
    </header>
    <form class="controls flex flex-wrap items-end gap-3" action="{{ route('academic.monitor') }}" method="get">
        <label>Bulan<input class="pkg-field block" type="month" required name="month" min="2027-01" max="2027-12" value="{{ $month }}"></label>
        <button class="btn-primary">Tampilkan</button>
        <a class="btn-secondary" href="{{ route('academic.monitor', ['month'=>$month, 'format'=>'csv']) }}">Unduh CSV (Excel)</a>
        <button class="btn-secondary" type="button" id="monitor-print">Cetak / Simpan PDF</button>
    </form>
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        @foreach(['Sesi'=>$counts['sessions'], 'Dengan jurnal / sesi KBM'=>$counts['journals'].' / '.$counts['linked'], 'Jurnal terlambat'=>$counts['late'], 'Cek sisa materi'=>$counts['carry'], 'Tanpa target terpetakan'=>$counts['missing']] as $label=>$value)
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
            <p class="text-sm">{{ $notes[$key] }}</p>
            @if($rows)
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="{{ $title }}">
                    <table class="w-full text-sm" style="min-width:{{ count($head) * 8 }}rem">
                        <thead><tr>@foreach($head as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach($rows as $row)
                                <tr>
                                    @foreach($row['cells'] as $cell)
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
