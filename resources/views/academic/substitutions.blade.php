@extends('layouts.app')
@section('title', 'Pengganti guru')
@section('content')
<div class="mx-auto max-w-5xl space-y-5 text-gray-900 dark:text-gray-100">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">Pengganti guru</h1>
        <a class="btn-secondary" href="{{ route('teacher-planning.index') }}">Perencanaan guru</a>
    </header>
    <p>Permohonan dari portal Guru. Penggantian hanya mengubah guru pada tugas yang sama, bukan waktu sesi atau RPP.</p>
    <p class="text-sm">Kandidat diurutkan menurut beban dan prioritas malam. Kompetensi dibandingkan dengan profil pemohon, bukan isi RPP. Periksa kecocokan materi sebelum menyetujui.</p>
    @if ($errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    @foreach (['Menunggu keputusan' => $pending, 'Riwayat keputusan' => $history] as $heading => $items)
        <section class="space-y-3">
            <h2 class="text-xl font-bold">{{ $heading }} ({{ $items->total() }})</h2>
            @forelse ($items as $item)
                @php($slot = $item->assignment)
                @php($session = $slot->session)
                <article class="pkg-card space-y-3 break-words p-4">
                    <h3 class="font-bold">#{{ $item->id }} · {{ $item->teacher->name }} · {{ $item->request_type === 'unable' ? 'Berhalangan' : 'Jadwal ulang' }}</h3>
                    <a class="underline" href="{{ route('teacher-planning.index', ['month' => $session->session_date->format('Y-m')]) }}">
                        {{ $session->session_date->format('d/m/Y') }} · {{ substr($session->start_time, 0, 5) }}–{{ substr($session->end_time, 0, 5) }} WIB · {{ strtoupper($session->rombel) }} · {{ $slot->role === 'main' ? 'Utama' : 'Cadangan' }}
                    </a>
                    <p>{{ $item->reason }}</p>
                    @if ($item->status === 'pending')
                        @if ($choices[$item->id]->isNotEmpty())
                            <h4 class="font-semibold">Rekomendasi pengganti</h4>
                            @if (Route::has('academic.substitutions.apply'))
                                <form method="POST" action="{{ route('academic.substitutions.apply', $item) }}" class="space-y-3">
                                    @csrf
                                    @foreach ($choices[$item->id] as $id => $choice)
                                        <label class="block">
                                            <input type="radio" name="teacher_profile_id" value="{{ $id }}" required>
                                            {{ $choice['name'] }} · {{ $choice['load'] }}/{{ $choice['limit'] ?: '∞' }} tugas bulan ini · {{ $choice['skills'] }}
                                        </label>
                                    @endforeach
                                    <label class="block">Catatan persetujuan<input class="pkg-field w-full" name="admin_note" maxlength="500"></label>
                                    <button class="btn-primary" type="submit">Setujui dan tugaskan pengganti</button>
                                </form>
                            @else
                                @foreach ($choices[$item->id] as $choice)
                                    <p>{{ $choice['name'] }} · {{ $choice['load'] }}/{{ $choice['limit'] ?: '∞' }} · {{ $choice['skills'] }}</p>
                                @endforeach
                                <p>Aksi penugasan belum diaktifkan.</p>
                            @endif
                        @else
                            <p>Tidak ada kandidat yang memenuhi syarat atau sesi tidak dapat diubah.</p>
                        @endif
                        <form method="POST" action="{{ route('teacher-planning.requests.status', $item) }}" class="space-y-2">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="status" value="rejected">
                            <label class="block">Alasan penolakan<input class="pkg-field w-full" name="admin_note" maxlength="500" required></label>
                            <button class="btn-secondary" type="submit">Tolak permohonan</button>
                        </form>
                    @else
                        <p class="font-semibold">{{ $item->status === 'approved' ? 'Disetujui' : 'Ditolak' }} · {{ $item->resolver?->name ?? '—' }} · {{ $item->resolved_at?->format('d/m/Y H:i') }}</p>
                        <p>{{ $item->admin_note }}</p>
                    @endif
                </article>
            @empty
                <p>Belum ada permohonan.</p>
            @endforelse
            {{ $items->links() }}
        </section>
    @endforeach
</div>
@endsection
