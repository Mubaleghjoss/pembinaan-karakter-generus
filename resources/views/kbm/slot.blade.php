<div class="space-y-2">
    @if($section !== 'review')
        <h3 class="font-bold">{{ \Illuminate\Support\Carbon::parse($row['date'])->locale('id')->isoFormat('D MMMM YYYY') }} · {{ strtoupper($row['rombel']) }} · {{ $row['start_time'] }}–{{ $row['end_time'] }}</h3>
        <p>{{ $row['teacher'] ?? 'Guru belum tersedia' }}</p>
    @elseif($editing)
        @include('kbm.plotting', ['session' => $row])
    @endif
    @isset($row['room'])
        <p>Ruang: {{ $row['room']['name'] }} · kapasitas efektif {{ $row['room']['capacity'] }}</p>
    @endisset
    @if($section === 'review' && !empty($plan['rooms']) && $row['editable'])
        <details><summary class="font-semibold">Penempatan ruang</summary>
        <form class="kb-fields" method="post" action="{{ route('staff.kbm.draft') }}">
            @csrf
            <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
            <input type="hidden" name="room[slot]" value="{{ $row['slot'] }}">
            <label>Pilih ruang<select class="pkg-field" name="room[name]">
                <option value="">Saran otomatis</option>
                @foreach($plan['rooms'] as $space)
                    <option @selected(($plan['room_locks'][$row['slot']] ?? null) === $space['name']) value="{{ $space['name'] }}">{{ $space['name'] }} ({{ $space['capacity'] }})</option>
                @endforeach
            </select></label>
            <button class="btn-secondary">Simpan ruang</button>
        </form></details>
    @endif
    @isset($row['headcount'])
        <p>Siswa aktif: {{ $row['headcount'] }} @if(!isset($row['room'])) · {{ isset($plan['capacity']) ? 'Kapasitas '.$plan['capacity'] : 'Ruang belum ditentukan' }} @endif</p>
        @if(!empty($row['merge_with']))<p>Saran: gabung dengan {{ $row['merge_with'] }}. Atur ulang rombel di draf baru dan periksa kembali.</p>@endif
    @endisset
    @if($section === 'review' && isset($plan['pins'][$row['slot']]))
        <p>Penugasan guru dikunci.</p>
    @endif
    @if(!empty($row['positions']))
        <div class="grid grid-cols-3 gap-1 text-sm">
            @foreach($row['positions'] as $position)
                <div class="pkg-card-soft min-w-0 p-2">
                    <strong>{{ $labels[$position['pos']] }}</strong>
                    <p>{{ $position['minutes'] }} menit</p>
                    @if(!empty($position['review_grades']))
                        <p class="text-xs">Latihan: {{ strtoupper(str_replace('_', ' ', implode(', ', $position['review_grades']))) }}</p>
                    @endif
                </div>
            @endforeach
        </div>
        <p class="text-xs">{{ count($row['positions']) === 3 ? '3 pos · 90 menit' : 'Satu pos dari rangkaian 90 menit' }}</p>
    @else
        <p>Belum ada pembagian pos.</p>
    @endif
    @if($section === 'calendar' && ! $shared)
        <a class="btn-secondary" href="{{ route($base.'show', $row['id']) }}">Buka sesi</a>
    @elseif($section !== 'calendar')
        @forelse(collect($row['targets'])->groupBy('grade') as $grade => $targets)
            <details @if($section !== 'review') open @endif>
                <summary class="font-bold">Materi {{ strtoupper(str_replace('_', ' ', $grade)) }} · {{ count($targets) }} target</summary>
                <ul class="text-sm">
                @foreach($targets as $unit)
                <li class="kb-topic" @if(!empty($unit['first_occurrence'])) id="target-{{ $unit['key'] }}" @endif>
                    <strong>{{ $labels[$unit['pos'] ?? ''] ?? 'Referensi' }} · {{ \App\Services\KbmEvidence::display($unit['title']) }}</strong>
                    <p>{{ \App\Services\KbmEvidence::display((string)$unit['unit']) }}</p>
                    @isset($unit['portion'])
                        <p>Porsi pertemuan: {{ $unit['portion'][1] - $unit['portion'][0] }} dari {{ $unit['portion'][2] }}</p>
                    @endisset
                    @isset($unit['reference'])
                        <p>Rujukan manual (belum diverifikasi): {{ $unit['reference']['source'] }} · {{ $unit['reference']['context'] }} · {{ $unit['reference']['type'] }} {{ $unit['reference']['from'] }}–{{ $unit['reference']['to'] }}</p>
                    @endisset
                    @if($section === 'review' && $plan['status'] === 'draft' && !empty($unit['first_occurrence']))
                        @include('kbm.reference', ['ref'=>$unit['reference'] ?? []])
                    @endif
                    @if($section === 'review' && isset($unit['locked_from']))
                        <span>Dikunci dari {{ $unit['locked_from'] }}</span>
                    @endif
                    @if($section === 'review' && $row['editable'] && isset($unit['piece']))
                        <details>
                            <summary class="cursor-pointer">Pindahkan atau kunci porsi</summary>
                            <form class="space-y-2" method="post" action="{{ route('staff.kbm.draft') }}">
                                @csrf
                                <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
                                <input type="hidden" name="move[piece]" value="{{ $unit['piece'] }}">
                                <label>Tanggal belajar (kosong untuk melepas kunci)<input class="pkg-field" type="date" name="move[date]" value="{{ $row['date'] }}"></label>
                                <button class="btn-secondary">Buat draf perubahan</button>
                            </form>
                        </details>
                    @endif
                </li>
                @endforeach
                </ul>
            </details>
        @empty
            <p>Belum ada target materi.</p>
        @endforelse
    @endif
</div>
