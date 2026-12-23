@extends('layouts.app')
@section('title', 'Periksa presensi')
@section('content')
<div class="pkg-panel space-y-4">
    <h1 class="pkg-page-heading">Presensi belum disimpan</h1>
    <p role="alert">{{ $message ?: 'Periksa kembali data dan jadwal.' }}</p>
    <a class="btn-secondary" href="{{ route('desk.attendance') }}">Kembali ke presensi</a>
</div>
@endsection
