@php
    $params = ['type'=>$type,'id'=>$profile->id] + $filters;
    $phone = $type === 'ortu' ? $profile->phone_wali : $profile->phone;
    $lastLogin = $type === 'ortu' ? $profile->ortu_last_login_at : $profile->last_login_at;
@endphp
<div class="box">
    <h3>{{ $profile->$name ?: $profile->$login }}</h3>
    <small>{{ $profile->$login }} · {{ $profile->kelompok_label ?: 'Tanpa kelompok' }}</small>
    <p>Kontak: {{ $phone ?: '—' }}</p>
    @if($family)
        <p>Generus: {{ $profile->nama }} · {{ $profile->phone ?: '—' }}<br>Wali: {{ $profile->nama_wali ?: '—' }} · {{ $profile->phone_wali ?: '—' }}</p>
        <p>{{ $grades[$profile->school_grade] ?? 'Rombel belum diatur' }} · {{ $profile->kelas?->nama ?: 'Tanpa kelas internal' }}<br>
        Pamong: {{ $profile->pamongAssignments->pluck('pamong.name')->join(', ') ?: '—' }}<br>
        Binaan: {{ $profile->activeKelompokBinaan->pluck('nama')->join(', ') ?: '—' }}</p>
    @else
        <p>{{ $profile->email ?: 'Tanpa email' }}</p>
    @endif
    <p>{{ $type === 'ortu' ? 'Kehadiran anak' : 'Kehadiran' }}: {{ $total ? "$present dari $total catatan (termasuk terlambat)" : 'Belum ada catatan' }}<br>{{ $progress }}</p>
    <small>Login terakhir: {{ $lastLogin?->format('d/m/Y H:i') ?: 'Belum tercatat' }}</small>
    <div class="flexline">
        @if($family)
            <a href="{{ route('siswa.show',$profile->id) }}">Detail Generus</a>
            @if($type === 'ortu' || $profile->ortu_username)
                <a data-panel href="{{ route('desk.people',['type'=>$type==='ortu'?'generus':'ortu','profile'=>$profile->id]) }}">Profil {{ $type==='ortu'?'Generus':'wali' }}</a>
            @endif
        @else
            <a href="{{ route('users.edit',$profile->id) }}">Kelola akun</a>
            @if($type === 'guru')<a href="{{ route('teacher-planning.index') }}">Pendataan Guru</a>@endif
            @if($type === 'pamong')<a href="{{ route('pamong.assign.form',$profile->id) }}">Atur binaan</a>@endif
        @endif
    </div>
</div>
<form class="box" method="post" action="{{ route('desk.people.update',$params) }}">
    @csrf
    @method('PATCH')
    <input type="hidden" name="current_username" value="{{ $profile->$login }}">
    <h3>Edit profil akun</h3>
    <label>Nama {{ $types[$type] }}<input name="name" value="{{ $profile->$name }}" maxlength="120" required></label>
    @if($family)<label>Telepon<input name="phone" type="tel" value="{{ $phone }}"></label>@endif
    <button>Simpan profil</button>
</form>
<details class="box">
    <summary>Atur kata sandi</summary>
    <form method="post" action="{{ route('desk.people.password',$params) }}" autocomplete="off">
        @csrf
        @method('PUT')
        <p>Perubahan dicatat untuk akun {{ $profile->$login }}. Gunakan 8 karakter hingga 72 bita.</p>
        <label>Ketik login akun tujuan<input name="current_username" required autocomplete="off"></label>
        <label>Kata sandi admin Anda<input name="current_password" type="password" required autocomplete="current-password"></label>
        <label>Kata sandi baru<input name="password" type="password" required minlength="8" autocomplete="new-password"></label>
        <label>Ulangi kata sandi baru<input name="password_confirmation" type="password" required autocomplete="new-password"></label>
        <button>Ganti kata sandi</button>
    </form>
</details>
<div class="box">
    <h3>Riwayat penggantian kata sandi</h3>
    @forelse($history[$profile->id] ?? [] as $entry)
        <p>{{ $entry['admin'] }} · {{ \Illuminate\Support\Carbon::parse($entry['at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</p>
    @empty
        <small>{{ $history === null ? 'Riwayat tidak tersedia.' : 'Belum ada catatan.' }}</small>
    @endforelse
</div>
