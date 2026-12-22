@extends('layouts.app')
@section('title', 'Tautan APK Staging')

@section('content')
<div class="mx-auto max-w-4xl space-y-5 px-4 py-8 text-gray-900 dark:text-gray-100 sm:px-6">
    <div class="pkg-page-header">
        <div>
            <h1 class="pkg-page-heading">Tautan APK Staging</h1>
            <p class="pkg-page-subheading">Bagikan hanya kepada penguji yang disetujui.</p>
        </div>
        <a class="pkg-btn-secondary px-4 py-2" href="{{ route('teacher-planning.index') }}#akun-guru">Pendataan Guru · Data Kesediaan Guru</a>
    </div>
    <section class="pkg-panel space-y-3 p-5">
        <h2 class="font-semibold">Status unduhan: {{ $stateError ? 'Status tidak terbaca, akses ditolak' : ($active ? 'Aktif' : 'Nonaktif') }}</h2>
        @if($size)
            <p>pkg-staging.apk · {{ number_format($size / 1048576, 2, ',', '.') }} MB</p>
        @else
            <p>Berkas uji belum tersedia. Minta pengelola server memasang APK staging.</p>
        @endif
        @if($notice)<p role="status">{{ $notice }}</p>@endif
        <form method="post" action="{{ route('admin.staging-apk') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <input type="hidden" name="action" value="create">
            <label>Masa berlaku (1–72 jam)
                <input class="pkg-field mt-1 block" type="number" name="hours" min="1" max="72" required value="{{ $hours }}">
            </label>
            <button class="pkg-btn-primary px-4 py-2 disabled:opacity-50" @disabled(!$active || !$size)>Buat tautan</button>
        </form>
        @error('hours')<p role="alert">Masukkan bilangan bulat 1–72 jam.</p>@enderror
        @if($link)
            <div class="pkg-card-soft space-y-3 p-4" id="hasil-tautan" style="scroll-margin-top:6rem">
                <p class="font-bold">Aktif sampai {{ $expiresAt }} WIB</p>
                <label for="tester-link">Tautan penguji · jangan bagikan ke publik</label>
                <textarea class="pkg-field block w-full p-3" rows="5" id="tester-link" readonly autocomplete="off" spellcheck="false" dir="ltr">{{ $link }}</textarea>
                <div class="flex flex-wrap gap-3">
                    <button type="button" class="btn-primary" id="copy-tester">Salin tautan</button>
                    <a class="btn-secondary" href="{{ $link }}" rel="noopener noreferrer" target="_blank">Buka halaman unduhan</a>
                </div>
                <p role="status" id="copy-status">Jika perlu, pilih seluruh teks dan salin secara manual.</p>
            </div>
            <script>
            (() => {
                const field = document.getElementById('tester-link');
                const message = document.getElementById('copy-status');
                const select = () => { field.focus(); field.select(); field.setSelectionRange(0, field.value.length); };
                field.addEventListener('click', select);
                document.getElementById('copy-tester').addEventListener('click', async () => {
                    select();
                    try {
                        await navigator.clipboard.writeText(field.value);
                        message.textContent = 'Tautan disalin.';
                    } catch {
                        select();
                        message.textContent = 'Browser tidak mengizinkan salin otomatis. Tekan Ctrl+C atau pilih Salin di HP.';
                    }
                });
                @if(request()->isMethod('post'))
                    document.getElementById('hasil-tautan').scrollIntoView({block: 'center'});
                @endif
            })();
            </script>
        @endif
        <p class="text-sm">Tautan terakhir yang Anda buat dapat dibuka kembali selama sesi login ini. Membuat tautan baru tidak mencabut tautan sebelumnya.</p>
    </section>
    <section class="pkg-panel space-y-3 p-5">
        <h2 class="font-semibold">Periksa tautan lama</h2>
        <form method="post" action="{{ route('admin.staging-apk') }}" class="space-y-3" autocomplete="off">
            @csrf
            <input type="hidden" name="action" value="check">
            <label class="block">Tempel tautan halaman /download_app lengkap
                <input class="pkg-field mt-2 block w-full" name="tester_url" type="url" maxlength="512" required spellcheck="false">
            </label>
            <button class="btn-secondary">Periksa tautan</button>
        </form>
    </section>
    <section class="pkg-panel space-y-3 p-5">
        <h2 class="font-semibold">Cabut akses</h2>
        <p>Semua tautan halaman dan berkas lama, termasuk dari perintah server, akan berhenti berfungsi. Mengaktifkan kembali tidak memulihkan tautan lama.</p>
        <form method="post" action="{{ route('admin.staging-apk') }}" class="flex flex-wrap gap-3" onsubmit="return confirm('Cabut semua tautan lama?')">
            @csrf
            <button name="action" value="rotate" class="pkg-btn-secondary px-4 py-2">{{ $active ? 'Cabut semua tautan' : 'Aktifkan dengan tautan baru' }}</button>
            @if($active)
                <button name="action" value="disable" class="btn-danger px-4 py-2">Cabut dan nonaktifkan</button>
            @endif
        </form>
    </section>
</div>
@endsection
