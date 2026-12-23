@extends('layouts.app')
@section('title', 'Tambah Guru')
@section('content')
<section class="pkg-panel mx-auto max-w-xl space-y-4 p-6">
    <h1 class="pkg-page-heading">Tambah Guru</h1>
    <p class="pkg-page-subheading">Sampaikan kredensial secara pribadi. Guru harus mengganti password, melengkapi kompetensi dan ketersediaan, serta menandatangani sendiri di web sebelum bisa dijadwalkan.</p>
    @if(session('success')) <p role="status">{{ session('success') }}</p> @endif
    @if($errors->any())
        <ul role="alert" class="text-red-700 dark:text-red-300">
            @foreach($errors->all() as $error) <li>{{ $error }}</li> @endforeach
        </ul>
    @endif
    <form action="{{ route('desk.guru.store') }}" method="POST" autocomplete="off" class="grid gap-4">
        @csrf
        <label>Nama lengkap<input name="name" class="pkg-field w-full" value="{{ old('name') }}" minlength="3" maxlength="160" required></label>
        <label>Kelompok<select name="kelompok" class="pkg-field w-full" required>
            <option value="">Pilih kelompok</option>
            @foreach($groups as $key => $label)
                <option value="{{ $key }}" @selected(old('kelompok') === $key)>{{ $label }}</option>
            @endforeach
        </select></label>
        <label>WhatsApp<input type="tel" name="whatsapp" class="pkg-field w-full" value="{{ old('whatsapp') }}" placeholder="081234567890" maxlength="24" required></label>
        <label>Username<input name="username" class="pkg-field w-full" value="{{ old('username') }}" minlength="3" maxlength="45" placeholder="guru.ahmad" required></label>
        <label>Password awal<input type="password" name="password" autocomplete="new-password" class="pkg-field w-full" minlength="8" maxlength="72" required></label>
        <button class="btn-primary justify-center">Buat akun Guru</button>
    </form>
</section>
@endsection
