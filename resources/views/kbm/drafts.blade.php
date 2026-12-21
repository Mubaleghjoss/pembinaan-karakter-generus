<section id="plotting" class="pkg-card space-y-3 p-4">
    <h2 class="font-bold">Plotting guru · Draf saya</h2>
    @forelse($drafts['records'] as $draft)
        <a class="pkg-card-soft flex flex-wrap items-center justify-between gap-2 p-3" href="{{ route('staff.kbm.review', $draft['id']) }}#plotting">
            <span>Semester {{ $draft['semester'] }} · mulai {{ $draft['start_time'] }} WIB<br>
                <small>Dibuat {{ $draft['created_at'] }} · {{ substr($draft['id'], 0, 8) }}</small>
            </span>
            <strong>Atur guru →</strong>
        </a>
    @empty
        <p>Belum ada draf di halaman ini. <a class="underline" href="{{ route('staff.kbm.wizard') }}">Susun draf baru</a></p>
    @endforelse
    <nav class="flex gap-3" aria-label="Halaman draf">
        @if($drafts['page'] > 1)
            <a class="btn-secondary" href="{{ route('staff.kbm.index', ['page' => $drafts['page'] - 1]) }}#plotting">Sebelumnya</a>
        @endif
        @if($drafts['more'])
            <a class="btn-secondary" href="{{ route('staff.kbm.index', ['page' => $drafts['page'] + 1]) }}#plotting">Berikutnya</a>
        @endif
    </nav>
</section>
