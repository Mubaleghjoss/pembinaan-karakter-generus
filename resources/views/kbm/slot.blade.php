<div class="space-y-2">
    <h3 class="font-bold">{{ $row['date'] }} · {{ strtoupper($row['rombel']) }} · {{ $row['start_time'] }}–{{ $row['end_time'] }}</h3>
    <p>{{ $row['teacher'] ?? 'Guru belum tersedia' }}</p>
    @isset($row['room'])
        <p>Ruang: {{ $row['room']['name'] }} · kapasitas efektif {{ $row['room']['capacity'] }}</p>
    @endisset
    @if($section === 'review' && !empty($plan['rooms']) && $row['editable'])
        <form method="post" action="{{ route('staff.kbm.draft') }}">
            @csrf
            <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
            <input type="hidden" name="room[slot]" value="{{ $row['slot'] }}">
            <label>Penempatan ruang<select class="pkg-field" name="room[name]">
                <option value="">Saran otomatis</option>
                @foreach($plan['rooms'] as $space)
                    <option @selected(($plan['room_locks'][$row['slot']] ?? null) === $space['name']) value="{{ $space['name'] }}">{{ $space['name'] }} ({{ $space['capacity'] }})</option>
                @endforeach
            </select></label>
            <button class="btn-secondary">Terapkan ke draf baru</button>
        </form>
    @endif
    @isset($row['headcount'])
        <p>Siswa aktif: {{ $row['headcount'] }} / {{ $row['room']['capacity'] ?? $plan['capacity'] ?? 'ruang belum tersedia' }}</p>
        @if($row['merge_with'])<p>Saran: gabung dengan {{ $row['merge_with'] }}. Atur ulang rombel di draf baru dan periksa kembali.</p>@endif
    @endisset
    @if($section === 'review' && isset($plan['pins'][$row['slot']]))
        <p>Guru dikunci · {{ substr($plan['pins'][$row['slot']],0,6) }}</p>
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
        <ul class="space-y-1 text-sm">
            @forelse($row['targets'] as $unit)
                <li @if(!empty($unit['first_occurrence'])) id="target-{{ $unit['key'] }}" class="scroll-mt-24" @endif>{{ strtoupper(str_replace('_', ' ', $unit['grade'])) }} · {{ $labels[$unit['pos'] ?? ''] ?? 'Referensi' }} · {{ \App\Services\KbmEvidence::display($unit['title']) }}: {{ \App\Services\KbmEvidence::display((string)$unit['unit']) }}
                    @isset($unit['reference'])
                        <p>Rujukan manual (belum diverifikasi): {{ $unit['reference']['source'] }} · {{ $unit['reference']['context'] }} · {{ $unit['reference']['type'] }} {{ $unit['reference']['from'] }}–{{ $unit['reference']['to'] }}</p>
                    @endisset
                    @if($section === 'review' && $plan['status'] === 'draft' && !empty($unit['first_occurrence']))
                        @include('kbm.reference', ['ref'=>$unit['reference'] ?? []])
                    @endif
                    @isset($unit['portion'])
                        (porsi {{ $unit['portion'][1] - $unit['portion'][0] }}/{{ $unit['portion'][2] }})
                    @endisset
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
            @empty
                <li>Belum ada target materi.</li>
            @endforelse
        </ul>
    @endif
</div>
