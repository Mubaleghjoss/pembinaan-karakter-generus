<section class="pkg-card space-y-2 p-4">
    <h2 class="font-bold">2. Pratinjau semester {{ $plan['semester'] }} · {{ $plan['status'] === 'published' ? 'Terbit' : 'Draf' }}</h2>
    <p>Simpan alamat halaman ini untuk membuka kembali. Buat draf baru untuk mengubah jadwal.</p>
    <p>Libur: {{ implode(', ', $plan['excluded_dates']) ?: 'Tidak ada' }}</p>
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
