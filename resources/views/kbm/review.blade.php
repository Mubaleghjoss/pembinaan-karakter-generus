<section class="pkg-card space-y-2 p-4">
    <h2 class="font-bold">2. Pratinjau semester {{ $plan['semester'] }} · {{ $plan['status'] === 'published' ? 'Terbit' : 'Draf' }}</h2>
    <p>{{ count($teacherCounts) }} guru bertugas · {{ $assigned }} sesi terisi · {{ count($plan['sessions']) - $assigned }} sesi kosong</p>
    @if($role === 'admin')
        <nav aria-label="Alat akademik" class="flex flex-wrap gap-2">
            <a class="btn-secondary" href="{{ route('academic.dashboard', $plan['status'] === 'draft' ? ['draft' => $plan['id']] : []) }}">Dashboard Akademik</a>
            <a class="btn-secondary" href="{{ route('staff.kbm.rpp', $plan['id']) }}">RPP per pertemuan</a>
            @if($plan['status'] === 'draft')
                <a class="btn-primary" href="{{ route('staff.kbm.balance', $plan['id']) }}">Matriks & pemerataan guru</a>
            @endif
        </nav>
    @endif
    <p>Libur: {{ implode(', ', $plan['excluded_dates']) ?: 'Tidak ada' }}</p>
    @foreach($plan['groups'] ?? [] as $scope => $groups)
        <p>{{ $scope }}: {{ $groups }}</p>
    @endforeach
    @if($plan['status'] === 'draft')
        <form method="post" action="{{ route('staff.kbm.draft') }}">
            @csrf
            <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
            <button class="btn-secondary">Susun ulang dengan kunci tersimpan</button>
        </form>
    @endif
</section>
@if($role === 'admin' && $plan['status'] === 'draft')
    @include('kbm.plotting')
@endif
<section class="pkg-card space-y-2 p-4">
    @include('kbm.coverage', ['coverage' => $plan['coverage']])
    @foreach($plan['gaps'] as $gap)
        <p class="text-red-700 dark:text-red-300">{{ $gap }}</p>
    @endforeach
</section>
<div class="grid gap-3 sm:grid-cols-2">
    @forelse($plan['sessions'] as $row)
        <article class="pkg-card p-3">@include('kbm.slot')</article>
    @empty
        <p class="pkg-empty-state">Belum ada sesi.</p>
    @endforelse
</div>
@if($plan['publishable'])
    <form method="post" action="{{ route('staff.kbm.release', $plan['id']) }}" class="pkg-card space-y-3 p-4" autocomplete="off">
        @csrf
        <h2 class="font-bold">3. Terbitkan satu kali untuk semester ini</h2>
        <label class="block"><input class="pkg-check" type="checkbox" name="confirm" value="1" required> Saya sudah memeriksa seluruh jadwal, guru dan materi.</label>
        <button class="btn-success">Terbitkan jadwal</button>
    </form>
@endif
