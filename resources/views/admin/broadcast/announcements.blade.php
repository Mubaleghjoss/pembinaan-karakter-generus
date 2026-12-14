@extends('layouts.app')
@section('title', 'Pengumuman Aplikasi')
@section('content')
<div class="max-w-5xl mx-auto space-y-5 px-4 py-6">
    <div class="pkg-page-header">
        <h1 class="pkg-page-heading">Pengumuman Aplikasi</h1>
        <div class="pkg-page-actions">
            <a class="btn-secondary" href="{{ route('admin.broadcast.index') }}">Siaran Chat</a>
            <a class="btn-primary" href="{{ route('admin.announcements.index') }}">Draf baru</a>
        </div>
    </div>
    @foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
    @if(session('success'))<p role="status">{{ session('success') }}</p>@endif
    @if(!$item?->publish_at)
    <form method="post" enctype="multipart/form-data" class="pkg-card space-y-4" action="{{ $item ? route('admin.announcements.update', $item) : route('admin.announcements.store') }}">
        @csrf
        <label class="block">Judul<input class="pkg-field" name="title" required maxlength="120" value="{{ old('title', $item?->title) }}"></label>
        <label class="block">Isi<textarea class="pkg-field" rows="6" name="body" maxlength="10000" required>{{ old('body', $item?->body) }}</textarea></label>
        <label class="block">Tautan HTTPS<input class="pkg-field" type="url" name="link" value="{{ old('link', $item?->link) }}"></label>
        <label class="block">Prioritas<select class="pkg-field" name="priority"><option value="normal">Normal</option><option value="important" @selected(old('priority', $item?->priority) === 'important')>Penting</option></select></label>
        <div class="grid gap-4 sm:grid-cols-2">
            <label>Gambar (maks. 4 MB)<input class="pkg-field" type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
            <label>PDF (maks. 10 MB)<input class="pkg-field" type="file" name="pdf" accept="application/pdf"></label>
            <label>Sasaran<select class="pkg-field" name="audience[type]" required>
                <option value="">Pilih sasaran</option>
                @foreach(['individual'=>'Perorangan','grade'=>'Kelas sekolah','pamong'=>'Binaan pamong','kelompok'=>'Kelompok binaan','role'=>'Semua dalam peran','all'=>'Semua akun termasuk orang tua'] as $key=>$label)
                    <option value="{{ $key }}" @selected(old('audience.type', $item?->audience['type'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>Peran (staf hanya untuk peran atau perorangan)<select class="pkg-field" name="audience[role]">
                @foreach(['siswa'=>'Siswa','ortu'=>'Orang tua','staff'=>'Staf'] as $key=>$label)
                    <option value="{{ $key }}" @selected(old('audience.role', $item?->audience['role'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>Kelas (khusus sasaran kelas)<select class="pkg-field" name="audience[grade]">
                @foreach(\App\Support\TargetGrade::options() as $key=>$label)
                    <option value="{{ $key }}" @selected(old('audience.grade', $item?->audience['grade'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>ID pamong, kelompok atau akun (orang tua: ID siswa)<input class="pkg-field" type="number" min="1" name="audience[target_id]" value="{{ old('audience.target_id', $item?->audience['target_id'] ?? '') }}"></label>
        </div>
        <button class="btn-primary">Simpan draf dan pratinjau</button>
    </form>
    @endif
    @if($item)
    <section class="pkg-card space-y-3 break-words">
        <h2 class="pkg-page-heading">{{ $item->title }} · {{ $item->priority === 'important' ? 'Penting' : 'Normal' }}</h2>
        <p class="whitespace-pre-wrap">{{ $item->body }}</p><p>{{ $item->link }}</p>
        @foreach(['image'=>'Gambar','pdf'=>'PDF'] as $kind=>$label)
            @if($item->$kind)<a class="btn-secondary" href="{{ route('admin.announcements.file', [$item, $kind]) }}">Unduh {{ $label }}</a>@endif
        @endforeach
        @if(!$item->publish_at)
        <p>Perkiraan penerima draf tersimpan: {{ $preview['total'] }} @foreach($preview['roles'] as $role=>$count) · {{ $role }}: {{ $count }} @endforeach</p>
        <form method="post" action="{{ route('admin.announcements.publish', $item) }}" class="space-y-3">
            @csrf
            <label class="block">Terbit (WIB, kosong untuk sekarang)<input type="datetime-local" class="pkg-field" name="publish_at"></label>
            <label class="block">Berakhir (WIB, opsional)<input type="datetime-local" class="pkg-field" name="expires_at"></label>
            <button class="btn-success" @disabled(!$preview['total'])>Terbitkan draf tersimpan</button>
        </form>
        @else
        <p>Jadwal: {{ $item->publish_at }} sampai {{ $item->expires_at ?? 'tanpa batas' }} WIB</p>
        <p>Dibaca: {{ $stats['read'] }} / {{ $stats['total'] }}</p>
        @foreach($stats['roles'] as $row)<p>{{ $row->account_role }}: {{ $row->readers }}/{{ $row->recipients }} membaca · Kotak masuk: {{ $row->inbox_read }}/{{ $row->inbox }}</p>@endforeach
        @forelse($stats['deliveries'] as $row)<p>{{ $row->account_role }} · {{ $row->status }}: {{ $row->devices }} perangkat</p>@empty<p>Belum ada pengiriman perangkat.</p>@endforelse
        @endif
    </section>
    @endif
    <section class="pkg-card space-y-3">
        <h2 class="pkg-page-heading">Daftar dan statistik</h2>
        @forelse($items as $entry)
            <a class="block pkg-tab-link break-words" href="{{ route('admin.announcements.show', $entry) }}">{{ $entry->title }} · {{ ['draft'=>'Draf','scheduled'=>'Terjadwal','published'=>'Terbit','expired'=>'Berakhir','missed'=>'Terlewat'][$entry->state] }}</a>
        @empty<p class="pkg-empty-state">Belum ada pengumuman.</p>@endforelse
        {{ $items->links() }}
    </section>
</div>
@endsection
