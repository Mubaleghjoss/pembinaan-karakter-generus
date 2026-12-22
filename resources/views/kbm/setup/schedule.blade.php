<div class="grid gap-3 sm:grid-cols-2">
    <label>Semester<select class="pkg-field" name="semester" required>
        <option value="2" @selected(old('semester', '2') == '2')>2 · Januari–Juni</option>
        <option value="1" @selected(old('semester', '2') == '1')>1 · Juli–Desember</option>
    </select></label>
    <label>Mulai (WIB)<input class="pkg-field" type="time" min="18:00" max="22:29" name="start_time" value="{{ old('start_time', '19:30') }}" required></label>
</div>
<fieldset class="pkg-card-soft min-w-0 space-y-3 p-3">
    <legend class="font-semibold">Pembagian menit · total wajib 90</legend>
    <div class="grid gap-3 sm:grid-cols-3">
        @foreach($labels as $key => $title)
            <label>{{ $title }}<input class="pkg-field" type="number" data-minutes name="minutes[{{ $key }}]" value="{{ old('minutes.'.$key, 30) }}" min="1" max="88" required></label>
        @endforeach
    </div>
</fieldset>
<details class="pkg-card-soft space-y-2 p-3" @if($dateError || old('holidays') || old('changes')) open @endif>
    <summary class="cursor-pointer font-semibold">Hari libur dan perubahan durasi</summary>
    <p>Tulis satu tanggal per baris dengan urutan tahun-bulan-hari.</p>
    <label>Hari libur<textarea class="pkg-field" name="holidays" maxlength="4000" placeholder="2027-01-01">{{ old('holidays') }}</textarea></label>
    <label>Perubahan per tanggal (tanggal, menit Al-Qur’an, Hadits, lainnya)<textarea class="pkg-field" name="changes" maxlength="6000" placeholder="2027-01-04 40 25 25">{{ old('changes') }}</textarea></label>
</details>
