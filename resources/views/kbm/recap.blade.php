<form class="pkg-filter-bar" method="get" action="{{ route($base.'report') }}">
    <div class="pkg-filter-grid">
        <label>Periode<select class="pkg-field" name="period">
            @foreach(['day'=>'Harian','week'=>'Mingguan','month'=>'Bulanan','semester'=>'Semester','year'=>'Tahunan'] as $key=>$label)
                <option value="{{ $key }}" @selected($filters['period']===$key)>{{ $label }}</option>
            @endforeach
        </select></label>
        <label>Tanggal acuan<input class="pkg-field" type="date" name="date" min="2027-01-01" max="2027-12-31" required value="{{ $filters['date'] }}"></label>
        <label>Kelas<select class="pkg-field" name="grade"><option value="">Semua kelas saya</option>
            @foreach($report['grades'] as $item)<option @selected(($filters['grade'] ?? null)===$item['grade'])>{{ $item['grade'] }}</option>@endforeach
        </select></label>
        <button class="btn-primary">Tampilkan</button>
    </div>
</form>
<section class="pkg-card space-y-3 p-4">
    <h2 class="font-semibold">{{ $report['from'] }} sampai {{ $report['to'] }}</h2>
    <p>Tugas adalah jadwal, bukan presensi. Menit-kelas paralel bukan jam guru. Tanpa pemetaan: {{ $report['unmapped'] }} sesi. Tanda - berarti bukti belum tersedia.</p>
    <p>Penilaian hanya dari sesi selesai dalam periode. Pilih nama untuk rincian. Saran per {{ $report['as_of'] }}: rotasi untuk yang belum dinilai, remedial untuk nilai 1–2 (7 hari), murojaah untuk nilai 3–5 (14 hari). Bukan keputusan kelulusan.</p>
    <div class="flex flex-wrap gap-2">
        @foreach(['pdf'=>'Unduh PDF','xlsx'=>'Unduh Excel'] as $format=>$label)
            <a class="btn-secondary" href="{{ route($base.'report', $filters + ['format'=>$format]) }}">{{ $label }}</a>
        @endforeach
        @if(isset($filters['student']))<a class="btn-secondary" href="{{ route($base.'report', array_diff_key($filters, ['student'=>true])) }}">Semua siswa saya</a>@endif
    </div>
</section>
@if(!$report['grades'])<div class="pkg-empty-state">Belum ada sesi dalam cakupan Anda.</div>@endif
@foreach($tables as $title=>$table)
<section class="pkg-card p-4">
    <h2 class="font-semibold mb-3">{{ $title }}</h2>
    <div class="pkg-mobile-table overflow-x-auto"><table class="w-full text-sm text-left">
        <thead><tr>@foreach($table['head'] as $label)<th class="p-2">{{ $label }}</th>@endforeach</tr></thead>
        <tbody>@foreach($table['body'] as $row)<tr>
            @foreach($row['cells'] as $value)<td class="p-2" data-label="{{ $table['head'][$loop->index] }}">
                @if($loop->first && $row['student'])<a class="underline" href="{{ route($base.'report', ['student'=>$row['student']] + $filters) }}">{{ $value }}</a>
                @else {{ $value }} @endif
            </td>@endforeach
        </tr>@endforeach</tbody>
    </table></div>
</section>
@endforeach
