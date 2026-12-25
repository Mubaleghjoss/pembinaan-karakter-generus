@php
    $mode = $policyRule?->pamong_mode ?? 'auto';
    $selected = json_decode($policyRule?->pamong_ids ?? '[]', true);
    $grants = json_decode($policyRule?->officers ?? '[]', true);
    $checks = json_decode($policyRule?->methods ?? '["manual","qr","face"]', true);
@endphp
<fieldset class="space-y-3 min-w-0 w-full">
    <legend class="font-bold">Presensi acara</legend>
    <input type="hidden" name="policy_revision" value="{{ $policyRule?->revision ?? 0 }}">
    <input type="hidden" name="enabled" value="0">
    <label class="block"><input type="checkbox" class="pkg-check" name="enabled" value="1" @checked($policyRule?->enabled ?? $defaultEnabled)> Aktifkan presensi otomatis</label>
    <input type="hidden" name="public" value="0">
    <label class="block"><input type="checkbox" class="pkg-check" name="public" value="1" @checked($policyRule?->is_public)> Tampilkan jadwal dan izinkan pemindaian di halaman publik /scan-presensi</label>
    <div class="grid gap-3">
        <label>Buka sebelum mulai (menit)<input class="pkg-field" type="number" min="0" max="180" required name="early" value="{{ $policyRule?->early ?? 30 }}"></label>
        <label>Batas tepat waktu setelah mulai (menit)<input class="pkg-field" type="number" min="0" max="240" required name="late" value="{{ $policyRule?->late ?? 15 }}"></label>
        <label>Tutup setelah selesai (menit)<input class="pkg-field" type="number" min="0" max="180" required name="after_end" value="{{ $policyRule?->after_end ?? 0 }}"></label>
    </div>
    <fieldset class="flex flex-wrap gap-3"><legend>Metode (pilih minimal satu)</legend>
        @foreach(\App\Services\DeskAttendance::METHODS as $code=>$caption)
            <label><input class="pkg-check" type="checkbox" name="methods[]" value="{{ $code }}" @checked(in_array($code, $checks, true))> {{ $caption }}</label>
        @endforeach
    </fieldset>
    <label class="block">Target Pamong
        <select class="pkg-field" name="pamong_mode">
            <option value="auto" @selected($mode === 'auto')>Otomatis (binaan KBM / semua Pamong aktif PKG)</option>
            <option value="selected" @selected($mode === 'selected')>Pilih Pamong di bawah</option>
            <option value="none" @selected($mode === 'none')>Tanpa Pamong</option>
        </select>
    </label>
    <p class="text-sm">Untuk kegiatan, centang peserta Generus dan/atau Pamong di atas. Batas kelas kegiatan juga berlaku untuk Pamong binaan. Tanpa kedua jenis peserta, pengaturan presensi tidak berlaku.</p>
    <details><summary>Pilihan Pamong</summary>
        <div class="max-h-64 overflow-auto">
            @foreach($mentors as $mentor)
                <label class="block"><input class="pkg-check" type="checkbox" name="pamong_ids[]" value="{{ $mentor->id }}" @checked(in_array($mentor->id, $selected))> {{ $mentor->name }} #{{ $mentor->id }}</label>
            @endforeach
        </div>
    </details>
    <details><summary>Delegasi petugas per acara</summary>
        <div class="max-h-64 overflow-auto">
            @foreach($staff as $person)
                <fieldset class="flex gap-2 flex-wrap py-2"><legend>{{ $person->name }} #{{ $person->id }} · {{ $person->operationalRoleLabel() }}</legend>
                    @foreach(\App\Services\EventPolicy::FLAGS as $flag=>$caption)
                        <label><input class="pkg-check" type="checkbox" name="officers[{{ $person->id }}][]" value="{{ $flag }}" @checked(in_array($flag, $grants[$person->id] ?? [], true))> {{ $caption }}</label>
                    @endforeach
                </fieldset>
            @endforeach
        </div>
    </details>
</fieldset>
