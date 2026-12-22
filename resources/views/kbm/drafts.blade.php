<details id="plotting" class="pkg-card space-y-3 p-4" @if(request()->has('page')) open @endif>
    <summary class="cursor-pointer font-bold">Plotting guru · Draf saya ({{ count($drafts['records']) }} di halaman ini)</summary>
    @forelse($drafts['records'] as $draft)
        <a class="pkg-card-soft flex flex-wrap items-center justify-between gap-2 p-3" href="{{ route('staff.kbm.review', $draft['id']) }}#plotting">
            <span>Semester {{ $draft['semester'] }} · mulai {{ $draft['start_time'] }} WIB<br>
                <small>Dibuat {{ $draft['created_at'] ? \Carbon\CarbonImmutable::parse($draft['created_at'])->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j F Y, H:i:s') .' WIB' : '—' }}</small>
            </span>
            <strong class="underline">Atur guru →</strong>
        </a>
    @empty
        <p>Belum ada draf di halaman ini. <a class="underline" href="{{ route('staff.kbm.wizard') }}">Susun draf baru</a></p>
    @endforelse
    @if($drafts['page'] > 1 || $drafts['more'])
        <nav class="flex flex-wrap items-center gap-3" aria-label="Halaman draf">
            @if($drafts['page'] > 1)
                <a class="underline" href="{{ route('staff.kbm.index', ['page' => $drafts['page'] - 1]) }}#plotting">Sebelumnya</a>
            @endif
            <span>Halaman {{ $drafts['page'] }}</span>
            @if($drafts['more'])
                <a class="underline" href="{{ route('staff.kbm.index', ['page' => $drafts['page'] + 1]) }}#plotting">Berikutnya</a>
            @endif
        </nav>
    @endif
</details>
