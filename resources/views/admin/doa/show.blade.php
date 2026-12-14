@extends('layouts.app')
@section('title', $doa->judul)
@section('content')
<div class="w-full px-4 sm:px-6 lg:px-8 py-8">
    <div class="pkg-page-header"><h1 class="pkg-page-heading">{{ $doa->judul }}</h1><div class="flex gap-2"><a class="btn-secondary px-5 py-2.5" href="{{ route('admin.doa.index') }}">Kembali</a><a class="btn-primary px-5 py-2.5" href="{{ route('admin.doa.edit', $doa) }}">Edit</a></div></div>
    <div class="pkg-card-soft rounded-xl p-5 space-y-4">
        <div><h2 class="font-bold">Arab</h2><p dir="rtl" lang="ar" class="whitespace-pre-wrap text-xl">{{ $doa->arab }}</p></div>
        @foreach(['latin' => 'Latin', 'arti' => 'Arti', 'keterangan' => 'Keterangan'] as $field => $label)
        <div><h2 class="font-bold">{{ $label }}</h2><p class="whitespace-pre-wrap">{{ $doa->$field ?: '—' }}</p></div>
        @endforeach
    </div>
</div>
@endsection
