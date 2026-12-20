<section class="pkg-card p-4">@include('kbm.slot', ['row' => $lesson])</section>
<section class="pkg-card space-y-3 p-4">
    @if($duty)
        <h2 class="font-bold">Tugas aktual (WIB)</h2>
        @forelse($duty['records'] as $record)
            <p>{{ substr($record['teacher'],0,8) }} · {{ $record['in'] }} – {{ $record['out'] ?? 'Belum keluar' }} · {{ $record['seconds'] ?? '-' }} detik</p>
        @empty <p class="pkg-empty-state">Belum ada presensi guru.</p> @endforelse
        @if($role === 'guru')
            <form method="post" action="{{ route($base.'duty',$id) }}">
                @csrf @method('PUT')
                @if(!$duty['records'])<button class="btn-primary" name="action" value="in">Masuk saat sesi berlangsung</button>
                @elseif(!$duty['records'][0]['out'])<button class="btn-primary" name="action" value="out">Keluar</button>@endif
            </form>
        @elseif($duty['main'] && !$duty['records'])
            <details><summary>Penggantian darurat sebelum sesi dimulai</summary>
                <p>ID sesi: {{ $id }}. Untuk tukar, salin ID sesi lain dan pilih guru utamanya. Konfirmasi ulang secara manual.</p>
                @foreach(['cover'=>'Ganti','swap'=>'Tukar'] as $action=>$label)
                    <form class="space-y-2 p-2" method="post" action="{{ route($base.'duty',$id) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="main" value="{{ $duty['main'] }}">
                        @if($action==='swap')<label>ID sesi lain<input name="swap_with" class="pkg-field" required></label>@endif
                        <select class="pkg-field" name="teacher" required aria-label="Guru pengganti"><option value="">Pilih guru</option>
                            @foreach($duty['choices'] as $choice)<option value="{{ $choice['teacher'] }}">{{ $choice['name'] }} · {{ substr($choice['teacher'],0,8) }}</option>@endforeach
                        </select>
                        <label>Alasan<input class="pkg-field" name="reason" required maxlength="500"></label>
                        <button class="btn-primary" name="action" value="{{ $action }}">{{ $label }} guru utama</button>
                    </form>
                @endforeach
            </details>
        @endif
    @endif
    <h2 class="font-bold">Jurnal pribadi</h2>
    @if($lesson['can_submit'])
        <form autocomplete="off" class="space-y-3" method="post" action="{{ route($base.'journal', $id) }}">
            @csrf @method('PUT')
            @if($role === 'guru')
                <label>Pelaksanaan<select class="pkg-field" name="realization_status" required>
                    <option value="">Pilih status</option>
                    @foreach(['terlaksana','sebagian','tidak_terlaksana'] as $status)
                        <option value="{{ $status }}" @selected(($lesson['journal']['realization_status'] ?? null) === $status)>{{ ucfirst(str_replace('_',' ', $status)) }}</option>
                    @endforeach
                </select></label>
            @endif
            @foreach($fields as $field => $label)
                <label class="block">{{ $label }}<textarea class="pkg-field" name="{{ $field }}" maxlength="2000" @required(!in_array($field, ['obstacles','follow_up']))>{{ html_entity_decode($lesson['journal'][$field] ?? '', ENT_QUOTES | ENT_HTML5) }}</textarea></label>
            @endforeach
            <button class="btn-primary">{{ $lesson['journal'] ? 'Perbarui jurnal' : 'Simpan jurnal' }}</button>
        </form>
    @else
        <p>Jurnal tersedia setelah sesi terhubung dan selesai. Muat ulang saat waktunya tiba.</p>
    @endif
</section>
@if($report)
    @include('kbm.report', ['metrics' => $report['metrics'], 'write' => $report['can_write']])
@else
    <p class="pkg-empty-state">Ruang dan perkembangan belum tersedia.</p>
@endif
