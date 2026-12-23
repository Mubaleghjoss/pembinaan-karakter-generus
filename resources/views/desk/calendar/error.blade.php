@extends('layouts.app')
@section('title', 'Periksa kalender')
@section('content')
<section class="pkg-panel p-6 space-y-4">
    <h1 class="pkg-page-heading">Kalender belum diperbarui</h1>
    <p role="alert">{{ $message ?: 'Periksa data dan muat ulang jadwal.' }}</p>
    <a class="btn-secondary" href="{{ route('desk.calendar') }}">Kembali ke kalender</a>
</section>
@endsection
