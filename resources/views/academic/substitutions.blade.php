@extends('layouts.app')
@section('title', 'Pengganti guru')
@push('styles')
<style>
    #substitutions summary { cursor:pointer; padding:.5rem 0 }
    #substitutions .pkg-field { display:block; margin-top:.5rem }
    #substitutions .candidate { display:flex; gap:.75rem; align-items:baseline; cursor:pointer; padding:.75rem }
    @media (max-width:640px) {
        #substitutions button[type=submit] { width:100%; white-space:normal }
        #substitutions .candidate { padding:.5rem }
    }
</style>
@endpush
@section('content')
<div id="substitutions" class="mx-auto max-w-3xl space-y-5 text-gray-900 dark:text-gray-100">
    <header class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">Pengganti guru</h1>
    </header>
    <p>Pilih guru yang sesuai dengan materi. Waktu sesi dan RPP tetap sama.</p>
    <details>
        <summary>Cara memilih pengganti</summary>
        <p class="mb-2">Urutan mengikuti beban tugas dan prioritas malam. Kompetensi dibandingkan dengan profil pemohon, bukan isi RPP.</p>
        <a class="underline" href="{{ route('teacher-planning.index') }}">Perencanaan guru</a>
    </details>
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
                    <h3 class="text-lg font-bold">{{ $item->teacher->name }} · {{ $item->request_type === 'unable' ? 'Berhalangan' : 'Jadwal ulang' }}</h3>
                    <a class="underline" href="{{ route('teacher-planning.index', ['month' => $session->session_date->format('Y-m')]) }}">
                        {{ $session->session_date->copy()->locale('id')->translatedFormat('j F Y') }} · {{ substr($session->start_time, 0, 5) }}–{{ substr($session->end_time, 0, 5) }} WIB · {{ strtoupper($session->rombel) }} · {{ $slot->role === 'main' ? 'Utama' : 'Cadangan' }}
                    </a>
                    <p>Alasan #{{ $item->id }}: {{ $item->reason }}</p>
                    @if ($item->status === 'pending')
                        @if ($choices[$item->id]->isNotEmpty())
                            <h4 class="font-semibold" id="choices-{{ $item->id }}">Rekomendasi pengganti</h4>
                            @if (Route::has('academic.substitutions.apply'))
                                <form method="POST" action="{{ route('academic.substitutions.apply', $item) }}" class="space-y-3">
                                    @csrf
                                    <fieldset class="space-y-2" aria-labelledby="choices-{{ $item->id }}">
                                        @foreach ($choices[$item->id] as $id => $choice)
                                            <label class="candidate pkg-card-soft">
                                                <input type="radio" name="teacher_profile_id" value="{{ $id }}" required>
                                                <span>
                                                    <strong class="block">{{ $choice['name'] }}</strong>
                                                    <span class="text-sm">{{ $choice['load'] }}/{{ $choice['limit'] ?: '∞' }} tugas bulan ini · {{ $choice['skills'] }}</span>
                                                </span>
                                            </label>
                                        @endforeach
                                    </fieldset>
                                    <label class="block">Catatan persetujuan<input class="pkg-field w-full" name="admin_note" maxlength="500"></label>
                                    <button class="btn-primary" type="submit">Setujui pengganti</button>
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
                        <details>
                            <summary>Tolak permohonan</summary>
                            <form method="POST" action="{{ route('teacher-planning.requests.status', $item) }}" class="space-y-3">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="status" value="rejected">
                                <label class="block">Alasan penolakan<input class="pkg-field w-full" name="admin_note" maxlength="500" required></label>
                                <button class="btn-secondary" type="submit">Kirim penolakan</button>
                            </form>
                        </details>
                    @else
                        <p class="font-semibold">{{ $item->status === 'approved' ? 'Disetujui' : 'Ditolak' }} · {{ $item->resolver?->name ?? '—' }} · {{ $item->resolved_at?->copy()->locale('id')->translatedFormat('j M Y, H:i') }}</p>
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
