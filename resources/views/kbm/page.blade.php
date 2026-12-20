@extends($layout)
@section('title', 'KBM 2027')
@section('content')
<div class="mx-auto max-w-5xl space-y-5 break-words {{ $role === 'siswa' ? 'p-4' : '' }}">
    <header class="pkg-page-header">
        <div>
            <h1 class="pkg-page-heading">KBM 2027</h1>
            <p class="pkg-page-subheading">{{ ['teacher'=>'Pamong', 'guru'=>'Guru', 'siswa'=>'Siswa', 'admin'=>'Admin'][$role] }} · Waktu Indonesia Barat</p>
        </div>
        <nav class="pkg-page-actions flex flex-wrap gap-2">
            <a class="btn-secondary" href="{{ route($base.'index') }}">Jadwal saya</a>
            <a class="btn-secondary" href="{{ route($base.'index', ['kalender'=>'terbit']) }}">Kalender terbit</a>
            @if($role === 'admin')
                <a class="btn-primary" href="{{ route('staff.kbm.wizard') }}">Susun semester</a>
            @endif
        </nav>
    </header>
    @if($section === 'error')
        <div class="pkg-card p-4" role="alert"><strong>Belum tersimpan.</strong> {{ $message }} Kembali dan periksa isian atau muat ulang jadwal.</div>
    @else
        @include('kbm.'.$section)
    @endif
</div>
<script>
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) window.location.replace(@json(route($base.'index')));
    });
</script>
@endsection
