@extends('layouts.public')

@section('title', 'Uji coba PKGenerus Staging')

@section('content')
    <section class="mx-auto max-w-2xl px-4 py-10">
        <div class="pkg-panel-lg space-y-5">
            <h1 class="pkg-page-heading">Uji coba PKGenerus Staging</h1>
            <p>Versi Android ini khusus untuk penguji. Gunakan akun dan data uji, bukan data produksi. Jangan bagikan tautan atau berkas APK.</p>
            <ol class="list-decimal space-y-2 pl-5">
                <li>Buka tautan sementara dari koordinator pengujian di perangkat Android.</li>
                <li>Tekan tombol unduh, lalu buka berkas pkg-staging.apk setelah unduhan selesai.</li>
                <li>Pastikan aplikasi yang akan dipasang adalah versi staging. Jangan hapus aplikasi produksi.</li>
            </ol>
            @if ($apkUrl)
                <a class="btn-primary" href="{{ $apkUrl }}" rel="noreferrer" download>Unduh APK Staging</a>
            @elseif ($authorized)
                <p role="status">Berkas uji belum tersedia. Hubungi koordinator pengujian.</p>
            @else
                <p role="status">Unduhan memerlukan tautan penguji yang masih berlaku. Jika tautan sudah kedaluwarsa, minta tautan baru kepada koordinator pengujian.</p>
            @endif
        </div>
    </section>
@endsection
