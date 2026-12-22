@php
    $issues = [];
    $slotsByDay = $sessions->groupBy(fn($s) => $s['date'].' '.$s['rombel']);
    foreach ($plan['gaps'] as $gap) {
        $reason = $gap;
        $when = '';
        $match = null;
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:@(\d{2}:\d{2})@| )([^: ]+)(?: ([^:]+))?: (.+)$/uD', $gap, $parts)) {
            [, $date, $time, $group, $pos, $reason] = $parts;
            $when = \Illuminate\Support\Carbon::parse($date)->locale('id')->isoFormat('D MMMM YYYY').' · '.strtoupper(str_replace('_', ' ', $group));
            $matches = $slotsByDay->get($date.' '.$group, collect())->filter(fn($s) => (!$time || $s['start_time'] === $time) && (!$pos || isset($s['minutes'][$pos])));
            $match = $matches->count() === 1 ? $matches->first() : null;
            if ($time || $match) $when .= ' · '.($time ?: $match['start_time']);
            if ($pos) $when .= ' · '.($labels[$pos] ?? $pos);
        }
        $kind = match (true) {
            $reason === 'guru' => 'Guru belum ditugaskan',
            str_contains($reason, 'ruang'), str_contains($reason, 'kapasitas') => 'Ruang dan kapasitas',
            str_contains($reason, 'bentrok') => 'Jadwal bentrok',
            default => 'Perlu diperiksa',
        };
        $issues[$kind][] = [$when, $reason, $match['slot'] ?? null];
    }
@endphp
<section class="pkg-card space-y-2 p-4" aria-label="Kendala jadwal">
    <h2 class="font-bold">{{ count($plan['gaps']) }} kendala jadwal</h2>
    <p>Buka kategori, lalu pilih tanggal untuk memeriksa sesi.</p>
    @foreach($issues as $kind => $entries)
        <details>
            <summary class="font-semibold">{{ $kind }} ({{ count($entries) }})</summary>
            <ul class="kb-issues" tabindex="0" aria-label="{{ $kind }}">
                @foreach($entries as [$when, $reason, $slot])
                    <li>
                        @if($slot)<a class="underline" href="#slot-{{ $slot }}">{{ $when }}</a>@else{{ $when }}@endif
                        @if($reason !== 'guru' || !$when)<p>{{ ucfirst(str_replace('@', ' · ', $reason)) }}</p>@endif
                    </li>
                @endforeach
            </ul>
        </details>
    @endforeach
</section>
