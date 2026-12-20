<section class="pkg-card space-y-2 p-4">
    <h2 class="font-bold">{{ $role === 'guru' ? 'Ruang mengajar' : 'Perkembangan sesi' }}</h2>
    <p>Dinilai: {{ $metrics['assessed'] }}/{{ $metrics['possible'] }} pasangan siswa dan target · Cakupan: {{ $metrics['coverage'] === null ? '—' : round(100*$metrics['coverage'], 1).'%' }} · Rata-rata: {{ $metrics['mastery_mean'] === null ? '—' : round($metrics['mastery_mean'], 2).'/5' }}</p>
    <p>Menit per tingkat (paralel): {{ $metrics['planned_grade_minutes'] }} rencana, {{ $metrics['reported_grade_minutes'] }} dilaporkan, {{ $metrics['delivered_grade_minutes'] }} terlaksana.</p>
    @if($role === 'guru' && !$write)
        <p>Pengisian dibuka saat sesi dimulai. Muat ulang halaman.</p>
    @endif
    @isset($report['previous'])
        <h3 class="font-bold">Serah terima sebelumnya</h3>
        @forelse($report['previous'] as $item)
            <p>{{ strtoupper($item['grade']) }} · {{ $labels[$item['pos']] }}: {{ html_entity_decode($item['handover'], ENT_QUOTES | ENT_HTML5) }}</p>
        @empty
            <p>Belum ada pesan.</p>
        @endforelse
    @endisset
</section>
<h2 class="font-bold">Realisasi per tingkat dan pos</h2>
<div class="grid gap-3 sm:grid-cols-3">
    @foreach($report['deliveries'] as $d)
        <details class="pkg-card p-3">
            <summary class="cursor-pointer">{{ strtoupper($d['grade']) }} · {{ $labels[$d['pos']] }} · {{ $d['percent'] === null ? 'Belum dilaporkan' : $d['percent'].'%' }}</summary>
            @if($write)
                <form autocomplete="off" class="mt-3 space-y-2" method="post" action="{{ route($base.'room', $id) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="action" value="delivery">
                    <input type="hidden" name="grade" value="{{ $d['grade'] }}">
                    <input type="hidden" name="pos" value="{{ $d['pos'] }}">
                    <label>Terlaksana (%)<input class="pkg-field" name="percent" type="number" min="0" max="100" required value="{{ $d['percent'] }}"></label>
                    @foreach(['notes'=>'Catatan', 'handover'=>'Serah terima berikutnya'] as $field => $label)
                        <label>{{ $label }}<textarea class="pkg-field" maxlength="2000" name="{{ $field }}">{{ html_entity_decode($d[$field] ?? '', ENT_QUOTES | ENT_HTML5) }}</textarea></label>
                    @endforeach
                    <button class="btn-primary">Simpan realisasi</button>
                </form>
            @elseif($role === 'admin')
                <p>Catatan: {{ html_entity_decode($d['notes'] ?? '—', ENT_QUOTES | ENT_HTML5) }}</p>
                <p>Serah terima: {{ html_entity_decode($d['handover'] ?? '—', ENT_QUOTES | ENT_HTML5) }}</p>
            @endif
        </details>
    @endforeach
</div>
<h2 class="font-bold">Presensi dan penilaian individu</h2>
@forelse($report['students'] as $person)
    <details class="pkg-card space-y-3 p-4" @if($role === 'siswa') open @endif>
        <summary class="cursor-pointer font-bold">{{ $person['name'] }} · {{ strtoupper($person['grade']) }} · {{ $person['presence'] ?? 'Belum ada presensi' }}</summary>
        @if($write && $lesson['date'] === $today && !$person['presence'])
            <form autocomplete="off" class="space-y-2" method="post" action="{{ route($base.'room', $id) }}">
                @csrf @method('PUT')
                <input type="hidden" name="action" value="presence">
                <input type="hidden" name="student" value="{{ $person['student'] }}">
                <select class="pkg-field" name="status" aria-label="Presensi harian" required>
                    <option value="">Pilih presensi hari ini</option>
                    @foreach(['hadir','terlambat','izin','sakit','alpha'] as $status)
                        <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                    @endforeach
                </select>
                <button class="btn-primary">Catat presensi harian</button>
            </form>
        @endif
        @forelse($person['ratings'] as $score)
            <div class="pkg-card-soft space-y-2 p-3">
                <strong>{{ $labels[$targets[$score['target']]['pos']] }} · {{ \App\Services\KbmEvidence::display($targets[$score['target']]['title']) }} · Nilai sesi: {{ $score['rating'] ?? '—' }}</strong>
                @foreach($score['history'] as $attempt)
                    <p class="text-sm">{{ $attempt['at'] }} · {{ $attempt['lesson'] === $id ? 'Sesi ini' : 'Sesi lain' }}: {{ $attempt['rating'] ?? 'Dihapus' }}</p>
                @endforeach
                @if($write)
                    <form autocomplete="off" class="space-y-2" method="post" action="{{ route($base.'room', $id) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="action" value="assessment">
                        <input type="hidden" name="student" value="{{ $person['student'] }}">
                        <input type="hidden" name="target" value="{{ $score['target'] }}">
                        <select class="pkg-field" name="rating" required aria-label="Nilai baru">
                            <option value="">Pilih nilai</option>
                            @foreach(range(1,5) as $n)
                                <option>{{ $n }}</option>
                            @endforeach
                            <option value="clear">Hapus nilai sesi ini</option>
                        </select>
                        <label class="block"><input class="pkg-check" type="checkbox" name="verified" value="1" required> Saya telah memeriksa penilaian {{ $person['name'] }}</label>
                        <button class="btn-primary">Simpan nilai individu</button>
                    </form>
                    <details><summary>Nilai dengan rubrik (rata-rata dibulatkan)</summary>
                        <form method="post" class="space-y-2" action="{{ route($base.'room',$id) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="student" value="{{ $person['student'] }}">
                            <input type="hidden" name="target" value="{{ $score['target'] }}">
                            <p>Panduan pengamatan lokal, bukan standar resmi. Nilai sesuai bukti: 1 masih perlu banyak bantuan, 5 konsisten mandiri.</p>
                            @foreach($targets[$score['target']]['rubric_guide']['criteria'] as $key=>$label)
                                <label>{{ $label }} (1–5)<input class="pkg-field" type="number" min="1" max="5" required name="rubric[{{ $key }}]"></label>
                            @endforeach
                            <label><input class="pkg-check" type="checkbox" required name="verified" value="1"> Saya sudah memeriksa nilai</label>
                            <button class="btn-primary" name="action" value="assessment">Simpan rubrik</button>
                        </form>
                    </details>
                @endif
                @if($score['rubric'])
                    @foreach($targets[$score['target']]['rubric_guide']['criteria'] as $axis=>$label)
                        <p>{{ $label }}: {{ $score['rubric'][$axis] }}</p>
                    @endforeach
                @endif
                @if($score['assessment'])
                    @foreach($score['tasks'] as $task)
                        <p>{{ \App\Services\KbmEvidence::label($task['kind']) }} · {{ $task['due'] }} · {{ $task['done'] ? 'Selesai' : 'Terbuka' }}</p>
                    @endforeach
                    @if($write)
                        <form method="post" action="{{ route($base.'room',$id) }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="student" value="{{ $person['student'] }}">
                            <input type="hidden" name="target" value="{{ $score['target'] }}">
                            <input type="hidden" name="assessment" value="{{ $score['assessment'] }}">
                            <button class="btn-secondary" name="action" value="remedial">Tambah remedial (7 hari)</button>
                        </form>
                        @foreach($score['tasks'] as $task)
                            @if(!$task['done'])
                                <form method="post" action="{{ route($base.'room',$id) }}">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="student" value="{{ $person['student'] }}">
                                    <input type="hidden" name="target" value="{{ $score['target'] }}">
                                    <input type="hidden" name="assessment" value="{{ $score['assessment'] }}">
                                    <input type="hidden" name="task" value="{{ $task['id'] }}">
                                    <button class="btn-secondary" name="action" value="complete">Tandai selesai: {{ \App\Services\KbmEvidence::label($task['kind']) }}</button>
                                </form>
                            @endif
                        @endforeach
                    @endif
                @endif
            </div>
        @empty
            <p>Latihan tanpa target penilaian.</p>
        @endforelse
    </details>
@empty
    <p class="pkg-empty-state">Tidak ada siswa aktif dalam cakupan sesi.</p>
@endforelse
