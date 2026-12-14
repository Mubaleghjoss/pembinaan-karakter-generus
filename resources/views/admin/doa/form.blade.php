@extends('layouts.app')
@section('title', $doa->exists ? 'Edit Doa' : 'Tambah Doa')
@section('content')
<div class="w-full px-4 sm:px-6 lg:px-8 py-8">
    <div class="pkg-page-header"><h1 class="pkg-page-heading">{{ $doa->exists ? 'Edit Doa' : 'Tambah Doa' }}</h1><a class="btn-secondary px-5 py-2.5" href="{{ route('admin.doa.index') }}">Kembali</a></div>
    @if($errors->any())<div role="alert" class="mb-5 rounded-lg bg-red-50 p-4 text-red-800"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form method="POST" action="{{ $doa->exists ? route('admin.doa.update', $doa) : route('admin.doa.store') }}" class="pkg-card-soft rounded-xl p-5 space-y-4">
        @csrf
        @if($doa->exists) @method('PUT') @endif
        <div><label for="judul" class="block font-bold">Judul *</label><input class="pkg-field w-full" id="judul" name="judul" maxlength="255" required value="{{ old('judul', $doa->judul) }}"></div>
        @foreach(['arab' => 'Arab', 'latin' => 'Latin', 'arti' => 'Arti', 'keterangan' => 'Keterangan'] as $field => $label)
        <div><label for="{{ $field }}" class="block font-bold">{{ $label }}{{ $field === 'arab' ? ' *' : '' }}</label><textarea class="pkg-field w-full" id="{{ $field }}" name="{{ $field }}" rows="4" maxlength="20000" @if($field === 'arab') required dir="rtl" lang="ar" @endif>{{ old($field, $doa->$field) }}</textarea></div>
        @endforeach
        <button class="btn-primary px-5 py-2.5" type="submit">Simpan</button>
    </form>
</div>
@endsection
