@php
    // The draft controller translates text rows into nested planner inputs.
    $roomError = $errors->hasAny(['capacity', 'room_lines', 'rooms', 'rooms.*']);
    $groupError = $errors->hasAny(['group_lines', 'groups', 'groups.*']);
    $dateError = $errors->hasAny(['holidays', 'changes', 'excluded_dates', 'excluded_dates.*', 'overrides', 'overrides.*']);
    $timeError = $errors->hasAny(['semester', 'start_time', 'minutes', 'minutes.*']);
    $materialError = $errors->hasAny(['materials', 'materials.*', 'material_pos', 'material_pos.*']);
    $user = request()->user();
@endphp
<form id="kbm-setup" class="pkg-panel space-y-4 p-4" method="post" action="{{ route('staff.kbm.draft') }}" autocomplete="off">
    @csrf
    <header class="space-y-2">
        <h2 class="text-xl font-bold">Susun draf SMP dan SMA</h2>
        <p>KBM setiap Senin, Selasa, dan Jumat. Draf belum diterbitkan.</p>
        <div data-progress hidden>
            <span aria-live="polite"></span>
            <progress class="w-full" max="6" value="1" aria-label="Tahap penyusunan semester"></progress>
        </div>
    </header>
    @if($errors->any())
        <div class="pkg-card-soft p-3" role="alert">
            <strong>Draf belum dibuat. Periksa isian berikut:</strong>
            <ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif
    <section class="space-y-3" data-step="1" @if($roomError || $groupError) data-error @endif>
        <h3 class="font-bold" tabindex="-1">1. Kelas & ruang</h3>
        <p>Bawaan: kelas 7–9 dan 10–12 dalam dua rombel. Lanjutkan jika tidak perlu mengatur ruang atau mengubah rombel.</p>
        @include('kbm.setup.classes')
    </section>
    <section class="space-y-3" data-step="2">
        <h3 class="font-bold" tabindex="-1">2. Guru & kesediaan</h3>
        <p>Periksa data guru dan hari mengajar sebelum menyusun jadwal. Kesediaan guru tidak diverifikasi di langkah ini.</p>
        @if($user->isAdmin() || ($user->hasPamongMenuAccess('teacher_scheduling') && $user->hasPamongCrudPermission('teacher_scheduling', 'view')))
            <a class="underline" href="{{ route('teacher-planning.index') }}" target="_blank" rel="noopener">Buka pendataan guru (tab baru)</a>
            <p>Kembali ke tab ini setelah selesai.</p>
        @else
            <p>Minta pengelola pendataan guru untuk memeriksa kesediaan.</p>
        @endif
    </section>
    <section class="space-y-3" data-step="3" @if($timeError || $dateError) data-error @endif>
        <h3 class="font-bold" tabindex="-1">3. Kalender & jadwal</h3>
        @include('kbm.setup.schedule')
    </section>
    <section class="space-y-3" data-step="4" @if($materialError) data-error @endif>
        <h3 class="font-bold" tabindex="-1">4. Materi & RPP</h3>
        <p>Pilih tambahan materi per kelas bila diperlukan. Siapkan rujukan RPP untuk diperiksa di pratinjau.</p>
        @include('kbm.setup.materials')
    </section>
    <section class="space-y-3" data-step="5">
        <h3 class="font-bold" tabindex="-1">5. Plotting otomatis</h3>
        <p>Sistem akan menyusun jadwal dan penugasan guru sebagai draf. Jadwal belum akan diterbitkan.</p>
        <section class="pkg-card-soft space-y-2 p-3">
            <h4 class="font-bold">6. Periksa & terbitkan</h4>
            <p>Di halaman pratinjau, periksa jadwal guru, hari libur, dan saran ruang. Lengkapi rujukan sebelum menerbitkan.</p>
        </section>
    </section>
    <div class="flex flex-wrap gap-3">
        <button type="button" data-back class="btn-secondary" hidden>Kembali</button>
        <button type="button" data-next class="btn-primary" hidden>Lanjut</button>
        <button type="submit" class="btn-primary w-full sm:w-auto">Buat draf dan pratinjau</button>
    </div>
</form>
@include('kbm.setup.navigation')
