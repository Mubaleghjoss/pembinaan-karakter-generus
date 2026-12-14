@extends('layouts.app')
@section('title', 'Bank Doa')
@section('content')
<div class="w-full px-4 sm:px-6 lg:px-8 py-8">
    <div class="pkg-page-header"><div><h1 class="pkg-page-heading">Bank Doa</h1><p class="pkg-page-subheading">Kelola doa untuk aplikasi.</p></div><a class="btn-primary px-5 py-2.5" href="{{ route('admin.doa.create') }}">+ Tambah Doa</a></div>
    @if(session('success'))<div class="mb-5 rounded-lg bg-green-50 p-4 text-green-800">{{ session('success') }}</div>@endif
    <form method="GET" class="mb-5 flex gap-2"><input class="pkg-field" type="search" name="q" value="{{ $search }}" maxlength="200" placeholder="Cari judul"><button class="btn-primary px-5" type="submit">Cari</button></form>
    <div class="space-y-3">
    @forelse($items as $item)
        <div class="pkg-card-soft rounded-xl p-4"><h2 class="font-bold">{{ $item->judul }}</h2><p dir="rtl" lang="ar" class="my-3 whitespace-pre-wrap text-xl">{{ $item->arab }}</p><div class="flex flex-wrap gap-2"><a class="btn-secondary px-4 py-2" href="{{ route('admin.doa.show', $item) }}">Lihat</a><a class="btn-primary px-4 py-2" href="{{ route('admin.doa.edit', $item) }}">Edit</a><form method="POST" action="{{ route('admin.doa.destroy', $item) }}" onsubmit="return confirm('Hapus doa ini?')">@csrf @method('DELETE')<button class="btn-danger px-4 py-2" type="submit">Hapus</button></form></div></div>
    @empty
        <p>Belum ada doa.</p>
    @endforelse
    </div>
    <div class="mt-5">{{ $items->links() }}</div>
</div>
@endsection
