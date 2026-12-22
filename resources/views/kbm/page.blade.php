@extends($layout)
@section('title', 'KBM 2027')
@section('content')
@include('kbm.workspace-style')
<div class="kbm-workspace mx-auto max-w-5xl space-y-5 break-words {{ $role === 'siswa' ? 'p-4' : '' }}">
    <header class="pkg-page-header">
        <div>
            <h1 class="pkg-page-heading">{{ ['review'=>'Tinjau jadwal', 'wizard'=>'Susun jadwal', 'calendar'=>'Jadwal & jurnal', 'attendance'=>'Presensi guru', 'report'=>'Rekap KBM'][$section] ?? 'KBM' }} 2027</h1>
            <p class="pkg-page-subheading">{{ ['teacher'=>'Pamong', 'guru'=>'Guru', 'siswa'=>'Siswa', 'admin'=>'Admin', 'ortu'=>'Orang tua'][$role] }} · Waktu Indonesia Barat</p>
        </div>
        <details class="kbm-tools">
        <summary>Menu KBM</summary>
        <nav class="flex flex-wrap gap-2">
            @if($role === 'admin')<a class="btn-secondary" href="{{ route('academic.dashboard') }}">Dashboard Akademik</a>@endif
            <a class="btn-secondary" href="{{ route($base.'report') }}">Rekap KBM</a>
            @if($role !== 'ortu')
                <a class="btn-secondary" href="{{ route($base.'index') }}">Jadwal saya</a>
                <a class="btn-secondary" href="{{ route($base.'index', ['kalender'=>'terbit']) }}">Kalender terbit</a>
            @endif
            @if(in_array($role, ['guru', 'admin'], true))
                <a class="btn-secondary" href="{{ route($base.'attendance') }}">Presensi guru</a>
            @endif
        </nav>
        </details>
    </header>
    @if($role === 'admin' && $section === 'calendar')
        <nav aria-label="Pengelolaan KBM" class="grid gap-3 sm:grid-cols-3">
            <a class="btn-primary" href="{{ route('staff.kbm.wizard') }}">Rencana jadwal KBM</a>
            <a class="btn-secondary" href="{{ route('staff.kbm.index') }}#plotting">Plotting guru</a>
            <a class="btn-secondary" href="{{ route('teacher-materials.index') }}">Materi</a>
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
    function revealKbmItem() {
        let id;
        try { id = decodeURIComponent(location.hash.slice(1)); } catch { return; }
        const item = document.getElementById(id);
        if (!item?.closest('.kbm-workspace')) return;
        for (let parent = item; parent; parent = parent.parentElement) {
            if (parent.tagName === 'DETAILS') parent.open = true;
        }
        item.scrollIntoView({block: 'start'});
    }
    window.addEventListener('hashchange', revealKbmItem);
    revealKbmItem();
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) window.location.replace(@json(route($base.($role === 'ortu' ? 'report' : 'index'))));
    });
</script>
@endsection
