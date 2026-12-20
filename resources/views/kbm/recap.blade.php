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
    <p>Penilaian hanya dari sesi selesai dalam periode. Pilih nama untuk rincian. Saran per {{ $report['as_of'] }}: rotasi untuk yang belum dinilai, remedial untuk nilai 1–2 (7 hari), Deres hafalan untuk nilai 3–5 (14 hari). Bukan keputusan kelulusan.</p>
    <div class="flex flex-wrap gap-2">
        @foreach(['pdf'=>'Unduh PDF','xlsx'=>'Unduh Excel'] as $format=>$label)
            <a class="btn-secondary" href="{{ route($base.'report', $filters + ['format'=>$format]) }}">{{ $label }}</a>
        @endforeach
        @if(isset($filters['student']))<a class="btn-secondary" href="{{ route($base.'report', array_diff_key($filters, ['student'=>true])) }}">Semua siswa saya</a>@endif
    </div>
</section>
@if(!$report['grades'])<div class="pkg-empty-state">Belum ada sesi dalam cakupan Anda.</div>@endif
@if($report['duties'])
<section class="pkg-card p-4"><h2 class="font-semibold">Tugas aktual (masuk dan keluar tercatat)</h2>
    @foreach($report['duties'] as $d)<p>{{ $d['name'] }}: {{ $d['actual_seconds'] }} detik</p>@endforeach
</section>
@endif
@if($report['details'])
<section class="pkg-card p-4"><h2 class="font-semibold">Tindak lanjut tersimpan</h2>
    <p>Tugas dari penilaian terakhir tercantum dalam tabel jika tersedia.</p>
    <p>Untuk rapor pilih periode semester dan satu siswa.</p>
</section>
@endif
@isset($report['coaching'])
<section class="pkg-card p-4 space-y-3" id="langkah">
    <h2 class="font-semibold">Langkah berikutnya · {{ $report['students'][0]['name'] }}</h2>
    <p>Saran berdasarkan bukti dalam periode terpilih, bukan tugas baru atau nilai rapor. Latihan mandiri dan pendampingan bukan konfirmasi selesai oleh guru.</p>
    @forelse($report['coaching'] as $step)
        <div class="pkg-card-soft p-3">
            <strong>{{ $step['title'] }}</strong>
            <p>Dasar: {{ $step['reason'] }}</p>
            <p>{{ $step['action'] }}</p>
            @if($step['source'] === 'task')
                <a class="underline" href="{{ route($base.'report', $filters + ['window'=>'all']) }}#pengingat">Periksa pengingat lintas sesi</a>
            @endif
        </div>
    @empty
        <p class="pkg-empty-state">Belum ada bukti yang dapat digunakan untuk saran.</p>
    @endforelse
</section>
@endisset
@if(isset($report['verified_context']))
<section class="pkg-card space-y-3 p-4">
    <h2 class="font-semibold">Konteks terverifikasi · {{ $report['students'][0]['name'] }}</h2>
    <p>Aktivitas semester hingga {{ $report['as_of'] }}. Bukan nilai, bukti penguasaan, atau bagian rapor.</p>
    @if(empty($report['verified_context']['quran_days']) && empty($report['verified_context']['task_days']))
        <p class="pkg-empty-state">Belum ada bukti terverifikasi bertanggal yang tersedia.</p>
    @else
        <p>Tracer Quran · hari membaca: {{ $report['verified_context']['quran_days'] ?? '-' }}</p>
        <p>Tugas PKG · satu kali per tugas per hari: {{ $report['verified_context']['task_days'] ?? '-' }}</p>
        <p>29 Karakter Luhur · karakter aktif berbeda yang tertaut saat tugas diajukan: {{ $report['verified_context']['linked_characters'] ?? '-' }}</p>
        <p>Poin bersih yang dibukukan dalam periode untuk tugas tersebut: {{ $report['verified_context']['net_task_points'] ?? '-' }} (bukan saldo).</p>
    @endif
</section>
@endif
@if(array_key_exists('rapor',$report))
<section class="pkg-card space-y-3 p-4"><h2 class="font-semibold">Rapor semester</h2>
    @if($card = $report['rapor'])
        @foreach(array_filter([$card,$card['correction'] ?? null]) as $version)
        <p>Versi {{ $version['version'] }} · {{ $version['status']==='draft' ? 'Draf' : 'Terverifikasi' }} · {{ $version['summary']['student']['name'] }} · {{ $version['summary']['student']['assessed'] }}/{{ $version['summary']['student']['possible'] }} dinilai</p>
        @foreach($version['summary']['details'] as $item)
            <p>{{ \App\Services\KbmEvidence::display($item['title']) }}: {{ $item['rating'] ?? 'Belum dinilai' }}
                @if($item['rubric'])
                    @foreach($item['rubric_guide']['criteria'] ?? ['accuracy'=>'Ketepatan','fluency'=>'Kelancaran','independence'=>'Kemandirian'] as $axis=>$label)
                        · {{ $label }} {{ $item['rubric'][$axis] }}
                    @endforeach
                @endif
            </p>
            @foreach($item['tasks'] as $task)<p>{{ \App\Services\KbmEvidence::label($task['kind']) }} · {{ $task['due'] }} · {{ $task['done'] ? 'Selesai' : 'Terbuka' }}</p>@endforeach
        @endforeach
        @endforeach
        @if($card['status']==='verified')
            <a class="btn-secondary" href="{{ route($base.'report',$filters+['format'=>'rapor','version'=>$card['id']]) }}">Unduh PDF rapor terverifikasi</a>
            @if($role==='admin')
                @foreach($card['history'] as $entry)
                    <p>Versi {{ $entry['version'] }} · {{ ['draft'=>'Draf','verified'=>'Terverifikasi','superseded'=>'Draf diganti'][$entry['status']] }} · {{ \App\Services\KbmEvidence::display($entry['reason'] ?? '') }}
                        @if($entry['status']==='verified')<a class="underline" href="{{ route($base.'report',$filters+['format'=>'rapor','version'=>$entry['id']]) }}">Unduh PDF</a>@endif
                    </p>
                @endforeach
                <form method="post" action="{{ route('staff.kbm.rapor') }}">
                    @csrf
                    <input type="hidden" name="student" value="{{ $report['students'][0]['student'] }}">
                    <input type="hidden" name="date" value="{{ $report['from'] }}">
                    <input type="hidden" name="id" value="{{ $card['correction']['id'] ?? $card['id'] }}">
                    <label>Alasan koreksi<input class="pkg-field" required maxlength="500" name="reason"></label>
                    <button class="btn-secondary" name="action" value="correct">Susun draf koreksi dari bukti terkini</button>
                </form>
            @endif
        @endif
    @else <p class="pkg-empty-state">Belum ada rapor yang tersedia.</p> @endif
    @if($role==='admin' && (!$card || $card['status']==='draft' || isset($card['correction'])))
        <form method="post" action="{{ route('staff.kbm.rapor') }}">
            @csrf
            <input type="hidden" name="student" value="{{ $report['students'][0]['student'] }}">
            <input type="hidden" name="date" value="{{ $report['from'] }}">
            @unless(isset($card['correction']))<button class="btn-secondary" name="action" value="draft">Susun ulang draf</button>@endunless
            @if($card)
                <input type="hidden" name="id" value="{{ $card['correction']['id'] ?? $card['id'] }}">
                <button class="btn-primary" name="action" value="verify">Verifikasi dan kunci permanen (terbitkan)</button>
            @endif
        </form>
    @endif
</section>
@endif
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
