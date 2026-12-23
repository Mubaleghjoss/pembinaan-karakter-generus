@extends('layouts.app')
@section('title', 'Direktori akun')
@push('styles')
<style>
.people{--ink:#172e46;--line:#d7e2ec;--blue:#125a77;color:var(--ink);background:#f4f8fb;border-radius:20px;padding:clamp(12px,3vw,32px);font-size:15px;line-height:1.5;overflow-wrap:anywhere}
.people h1,.people h2{font-size:1.45rem;font-weight:750;margin:0}.people h3,.people summary{font-weight:700;cursor:pointer}.people .flexline{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:12px 0}.people .push{margin-inline-start:auto}.people a{color:var(--blue);text-decoration:underline;text-underline-offset:3px}.people .btn,.people button{display:inline-flex;align-items:center;padding:10px 14px;border-radius:10px;background:var(--blue);color:white;text-decoration:none;font-weight:600;cursor:pointer;min-height:44px}.people nav a{padding:10px;border-radius:10px}.people nav [aria-current]{background:#d6edf4;color:#14334e;font-weight:700;text-decoration:none}.people :focus-visible{outline:3px solid #df8300;outline-offset:2px}
.people label{display:block;font-weight:600;min-width:0}.people input,.people select{display:block;border:1px solid #9fb3c4;border-radius:9px;min-height:44px;width:100%;background:white;color:var(--ink);padding:8px 10px;font:inherit;font-weight:400}.people .filter{align-items:end}.people .filter label{flex:1 1 145px}.people .filter label:first-child{flex-grow:3}.people .entry,.people .box{background:white;border:1px solid var(--line);border-radius:12px;padding:14px;margin:8px 0}.people .entry{display:grid;grid-template-columns:2fr 1fr 1fr auto;align-items:center;gap:12px}.people .entry>*{min-width:0}.people small{display:block;font-size:.88rem;color:#49627a}.people .entry a{font-weight:650;display:block;padding:8px 0}.people .badge{color:#175d48;background:#daf6e9;padding:4px 9px;border-radius:8px;width:fit-content}.people .off{color:#874014;background:#ffeddb}
.people dialog{position:fixed;inset:0 0 0 auto;margin:0;width:min(510px,100%);height:100%;max-height:100%;max-width:100%;border:0;background:#f4f8fb;color:var(--ink);overflow:auto;overscroll-behavior:contain;padding:0 18px 28px}.people dialog::backdrop{background:#091d36a6}.people dialog header{position:sticky;top:0;background:#f4f8fb;padding:12px 0;border-bottom:1px solid var(--line);z-index:1}.people dialog label,.people dialog button,.people dialog p{margin-top:12px}.people .error{background:#fff0ee;color:#922e21;padding:12px}.people .success{background:#d7f4e6;color:#165944;padding:12px}body:has(.people dialog[open]){overflow:hidden}
@media(prefers-reduced-motion:no-preference){.people dialog[open]{animation:peopleIn .2s ease-out}@keyframes peopleIn{from{transform:translateX(100%)}}}
@media(max-width:680px){.people .entry{grid-template-columns:minmax(0,1fr) auto;gap:6px}.people .entry>div:nth-child(2){grid-row:2}.people .entry .badge{grid-column:2;grid-row:1}.people .filter label:first-child{flex-basis:100%}.people nav.flexline{gap:3px}}
</style>
@endpush
@section('content')
<section class="people" id="people-directory">
    <a href="{{ url('admin/kerja') }}">← Meja kerja</a>
    <div class="flexline">
        <h1>Direktori akun</h1>
        <a class="btn push" data-panel href="{{ route('desk.people', ['type'=>'generus','create'=>'generus'] + $filters) }}">+ Generus</a>
        @if(Route::has('desk.guru.create'))<a class="btn" href="{{ route('desk.guru.create') }}">+ Guru</a>@endif
    </div>
    <nav class="flexline" aria-label="Jenis akun">
        @foreach($types as $key=>$label)
            <a href="{{ route('desk.people', ['type'=>$key] + array_diff_key($filters,['page'=>1])) }}" @if($key === $type) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <form method="get" action="{{ route('desk.people') }}" class="flexline filter">
        <input type="hidden" name="type" value="{{ $type }}">
        <label>Cari akun<input type="search" name="q" maxlength="120" placeholder="Nama, login, telepon" value="{{ $filters['q'] ?? '' }}"></label>
        <label>Kelompok<select name="kelompok"><option value="">Semua</option>
            @foreach($options as $key=>$label)<option value="{{ $key }}" @selected(($filters['kelompok'] ?? '') === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <label>Status<select name="status"><option value="">Semua</option>
            @foreach(['active'=>'Aktif','inactive'=>'Nonaktif','locked'=>'Terkunci'] as $key=>$label)<option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <button>Terapkan</button><a href="{{ route('desk.people',['type'=>$type]) }}">Bersihkan</a>
    </form>
    <p>{{ $accounts->total() }} akun · {{ $types[$type] }}</p>
    @forelse($accounts as $row)
        @php
            $active = $family ? $row->canLogin() : $row->isActive();
            $locked = !$family && $row->isLocked();
            $label = $row->$name ?: $row->$login;
        @endphp
        <article class="entry">
            <div><strong>{{ $label }}</strong><small>{{ $row->$login }} @if($type==='ortu') · {{ $row->nama }} @endif</small></div>
            <div>{{ $row->kelompok_label ?: ($type === 'guru' ? $row->teacherProfile?->kelompokLabel() : null) ?: '—' }}<small>{{ $type==='ortu' ? $row->phone_wali : $row->phone }}</small></div>
            <span class="badge {{ !$active || $locked ? 'off' : '' }}">{{ $locked ? 'Terkunci' : ($active ? 'Aktif' : 'Nonaktif') }}</span>
            <a data-panel aria-haspopup="dialog" aria-label="Profil {{ $label }}" id="account-{{ $row->id }}" href="{{ route('desk.people',$filters + ['profile'=>$row->id]) }}">Profil →</a>
        </article>
    @empty
        <p class="box">Tidak ada akun yang sesuai. Coba ubah pencarian atau filter.</p>
    @endforelse
    <nav class="flexline" aria-label="Halaman akun">
        @if($accounts->previousPageUrl())<a href="{{ $accounts->previousPageUrl() }}">← Sebelumnya</a>@endif
        <span>{{ $accounts->currentPage() }} / {{ $accounts->lastPage() }}</span>
        @if($accounts->nextPageUrl())<a href="{{ $accounts->nextPageUrl() }}">Berikutnya →</a>@endif
    </nav>
    @if($create || $profile)
        <dialog aria-labelledby="people-heading" id="people-profile">
            <header class="flexline"><h2 id="people-heading">{{ $create ? 'Tambah Generus' : 'Profil '.$types[$type] }}</h2>
                <a class="push" id="close-people" autofocus href="{{ route('desk.people',$filters) }}">Tutup ×</a>
            </header>
            @if(session('people_success'))<p role="status" class="success">{{ session('people_success') }}</p>@endif
            @if($errors->people->any())
                <div class="error" role="alert"><strong>Belum disimpan</strong>
                    @foreach($errors->people->all() as $error)<p>{{ $error }}</p>@endforeach
                </div>
            @endif
            @if($create)
                @include('desk.people.create')
            @else
                @include('desk.people.profile')
            @endif
        </dialog>
    @endif
</section>
<script>
(() => {
    const root = document.getElementById('people-directory');
    const dialog = root.querySelector('dialog');
    const close = root.querySelector('#close-people');
    const key = 'desk.people.scroll';
    const main = root.closest('main');
    function remember() {
        try { sessionStorage.setItem(key, JSON.stringify([window.scrollY, main?.scrollTop])); } catch {}
    }
    root.querySelectorAll('[data-panel]').forEach(a => a.addEventListener('click', remember));
    if (!dialog) return;
    requestAnimationFrame(() => {
        try {
            const [y, top] = JSON.parse(sessionStorage.getItem(key) || '[0,0]');
            window.scrollTo(0, y);
            if (main) main.scrollTop = top;
        } catch {}
    });
    function dismiss(event) {
        event.preventDefault();
        const id = new URLSearchParams(location.search).get('profile');
        dialog.close();
        history.replaceState(null, '', close.href);
        (document.getElementById('account-' + id) || root.querySelector('[data-panel]')).focus({preventScroll:true});
        dialog.remove();
    }
    close.addEventListener('click', dismiss);
    dialog.addEventListener('cancel', dismiss);
    dialog.addEventListener('click', e => { if (e.clientX < dialog.getBoundingClientRect().left && e.target === dialog) dismiss(e); });
    dialog.showModal();
})();
</script>
@endsection
