@extends($layout)
@section('title', 'KBM 2027')
@section('content')
<div class="mx-auto max-w-5xl space-y-5 break-words {{ $role === 'siswa' ? 'p-4' : '' }}">
    <header class="pkg-page-header">
        <div>
            <h1 class="pkg-page-heading">KBM 2027</h1>
            <p class="pkg-page-subheading">{{ ['teacher'=>'Pamong', 'guru'=>'Guru', 'siswa'=>'Siswa', 'admin'=>'Admin', 'ortu'=>'Orang tua'][$role] }} · Waktu Indonesia Barat</p>
        </div>
        <nav class="pkg-page-actions flex flex-wrap gap-2">
            <a class="btn-secondary" href="{{ route($base.'report') }}">Rekap KBM</a>
            @if($role !== 'ortu')
                <a class="btn-secondary" href="{{ route($base.'index') }}">Jadwal saya</a>
                <a class="btn-secondary" href="{{ route($base.'index', ['kalender'=>'terbit']) }}">Kalender terbit</a>
            @endif
            @if(in_array($role, ['guru', 'admin'], true))
                <a class="btn-secondary" href="{{ route($base.'attendance') }}">Presensi guru</a>
            @endif
        </nav>
    </header>
    @if($role === 'admin')
        <nav aria-label="Pengelolaan KBM" class="grid gap-3 sm:grid-cols-3">
            <a class="btn-primary" href="{{ route('staff.kbm.wizard') }}">Rencana jadwal KBM</a>
            <a class="btn-primary" href="{{ route('staff.kbm.index') }}#plotting">Plotting guru</a>
            <a class="btn-primary" href="{{ route('teacher-materials.index') }}">Materi</a>
        </nav>
        @isset($drafts)
            @include('kbm.drafts')
        @endisset
    @endif
    @if($section === 'error')
        <div class="pkg-card p-4" role="alert"><strong>Belum tersimpan.</strong> {{ $message }} Kembali dan periksa isian atau muat ulang jadwal.</div>
    @else
        @if(isset($reminders)) @include('kbm.reminders') @endif
        @include('kbm.'.$section)
    @endif
</div>
<script>
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) window.location.replace(@json(route($base.($role === 'ortu' ? 'report' : 'index'))));
    });
</script>
@endsection
