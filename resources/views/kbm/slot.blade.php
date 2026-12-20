<div class="space-y-2">
    <h3 class="font-bold">{{ $row['date'] }} · {{ strtoupper($row['rombel']) }} · {{ $row['start_time'] }}–{{ $row['end_time'] }}</h3>
    <p>{{ $row['teacher'] ?? 'Guru belum tersedia' }}</p>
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
        <p class="text-xs">3 pos · 90 menit</p>
    @else
        <p>Belum ada pembagian pos.</p>
    @endif
    @if($section === 'calendar' && ! $shared)
        <a class="btn-secondary" href="{{ route($base.'show', $row['id']) }}">Buka sesi</a>
    @elseif($section !== 'calendar')
        <ul class="space-y-1 text-sm">
            @forelse($row['targets'] as $unit)
                <li>{{ strtoupper(str_replace('_', ' ', $unit['grade'])) }} · {{ $labels[$unit['pos'] ?? ''] ?? 'Referensi' }} · {{ $unit['title'] }}: {{ $unit['unit'] }}
                    @isset($unit['portion'])
                        (porsi {{ $unit['portion'][1] - $unit['portion'][0] }}/{{ $unit['portion'][2] }})
                    @endisset
                </li>
            @empty
                <li>Belum ada target materi.</li>
            @endforelse
        </ul>
    @endif
</div>
