<section class="pkg-card p-4">@include('kbm.slot', ['row' => $lesson])</section>
@if($duty)
<section class="pkg-card space-y-3 p-4">
        <h2 class="font-bold">Tugas aktual (WIB)</h2>
        @php
            $teacherNames = collect($duty['choices'] ?? [])->pluck('name', 'teacher');
            $duplicateNames = $teacherNames->duplicates();
            $dutyTime = static fn ($time) => \Carbon\CarbonImmutable::parse($time)->locale('id')->translatedFormat('j M Y, H:i:s');
        @endphp
        @forelse($duty['records'] as $record)
            <div class="pkg-card-soft space-y-1 p-3">
                <strong>{{ $role === 'guru' ? 'Presensi saya' : ($teacherNames[$record['teacher']] ?? 'Guru '.$loop->iteration) }}</strong>
                <p>Masuk: {{ $dutyTime($record['in']) }}</p>
                <p>Keluar: {{ $record['out'] ? $dutyTime($record['out']) : 'Belum keluar' }}</p>
                @isset($record['seconds'])<p>Durasi: {{ $record['seconds'] }} detik</p>@endisset
            </div>
        @empty <p class="pkg-empty-state">Belum ada presensi guru.</p> @endforelse
        @if($role === 'guru')
            <form method="post" action="{{ route($base.'duty',$id) }}">
                @csrf @method('PUT')
                @if(!$duty['records'])<button class="btn-primary" name="action" value="in">Masuk saat sesi berlangsung</button>
                @elseif(!$duty['records'][0]['out'])<button class="btn-primary" name="action" value="out">Keluar</button>@endif
            </form>
        @elseif($duty['main'] && !$duty['records'])
            <details><summary>Penggantian darurat sebelum sesi dimulai</summary>
                <p>Konfirmasi ulang secara manual setelah mengganti atau menukar guru.</p>
                @foreach(['cover'=>'Ganti','swap'=>'Tukar'] as $action=>$label)
                    <details class="pkg-card-soft my-2 p-3">
                    <summary class="cursor-pointer font-semibold">{{ $label }} guru utama</summary>
                    @if($action === 'swap')
                        <p>ID sesi ini: <span class="break-all select-all">{{ $id }}</span>. Salin ID dari sesi lain dan pilih guru utamanya.</p>
                    @endif
                    <form class="space-y-2 p-2" method="post" action="{{ route($base.'duty',$id) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="main" value="{{ $duty['main'] }}">
                        @if($action==='swap')<label>ID sesi lain<input name="swap_with" class="pkg-field" required></label>@endif
                        <select class="pkg-field" name="teacher" required aria-label="Guru pengganti"><option value="">Pilih guru</option>
                            @foreach($duty['choices'] as $choice)
                                <option value="{{ $choice['teacher'] }}">{{ $choice['name'] }}@if($duplicateNames->contains($choice['name'])) · {{ substr($choice['teacher'],0,8) }}@endif</option>
                            @endforeach
                        </select>
                        <label>Alasan<input class="pkg-field" name="reason" required maxlength="500"></label>
                        <button class="btn-primary" name="action" value="{{ $action }}">{{ $label }} guru utama</button>
                    </form>
                    </details>
                @endforeach
            </details>
        @endif
</section>
@endif
<section class="pkg-card space-y-3 p-4">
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
            <p>Maksimal 2.000 karakter per isian.</p>
            @foreach(array_diff_key($fields, ['obstacles'=>true, 'follow_up'=>true]) as $field => $label)
                <label class="block">{{ $label }}<textarea rows="4" class="pkg-field" name="{{ $field }}" maxlength="2000" required>{{ html_entity_decode($lesson['journal'][$field] ?? '', ENT_QUOTES | ENT_HTML5) }}</textarea></label>
            @endforeach
            @if($role === 'guru')
                <details class="pkg-card-soft space-y-2 p-3" @if(!empty($lesson['journal']['obstacles']) || !empty($lesson['journal']['follow_up'])) open @endif>
                    <summary class="cursor-pointer font-semibold">Kendala dan tindak lanjut (opsional)</summary>
                    @foreach(array_intersect_key($fields, ['obstacles'=>true, 'follow_up'=>true]) as $field => $label)
                        <label>{{ $label }}<textarea rows="3" class="pkg-field" name="{{ $field }}" maxlength="2000">{{ html_entity_decode($lesson['journal'][$field] ?? '', ENT_QUOTES | ENT_HTML5) }}</textarea></label>
                    @endforeach
                </details>
            @endif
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
