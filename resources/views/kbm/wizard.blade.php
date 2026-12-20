<form class="pkg-panel space-y-4 p-4" method="post" action="{{ route('staff.kbm.draft') }}" autocomplete="off">
    @csrf
    <h2 class="font-bold">1. Susun draf SMP dan SMA</h2>
    <p>Senin, Selasa, Jumat · Periksa jadwal guru dan hari libur sebelum menerbitkan.</p>
    <label class="block">Kapasitas tiap ruang (opsional, siswa aktif)<input class="pkg-field" type="number" min="1" max="1000" name="capacity"></label>
    <label class="block">Daftar ruang (opsional, satu nama dan kapasitas per baris)<textarea name="room_lines" class="pkg-field" placeholder="Aula 40&#10;Ruang Barat 20">{{ old('room_lines') }}</textarea></label>
    <p>Setiap rombel paralel mendapat ruang berbeda. Batas kapasitas di atas tetap berlaku jika lebih kecil. Periksa saran ruang dan lengkapi rujukan pada pratinjau.</p>
    <label class="block">Semester<select class="pkg-field" name="semester">
        <option value="2">2 · Januari–Juni</option><option value="1">1 · Juli–Desember</option>
    </select></label>
    <label class="block">Mulai (WIB)<input class="pkg-field" type="time" min="18:00" max="22:29" name="start_time" value="19:30" required></label>
    <fieldset>
        <legend>Pembagian menit · total wajib 90</legend>
        <div class="grid grid-cols-3 gap-2">
            @foreach($labels as $key => $title)
                <label>{{ $title }}<input class="pkg-field" type="number" name="minutes[{{ $key }}]" value="30" min="1" max="88" required></label>
            @endforeach
        </div>
    </fieldset>
    <label class="block">Hari libur (satu tanggal per baris)<textarea class="pkg-field" name="holidays" placeholder="2027-01-01"></textarea></label>
    <label class="block">Perubahan per tanggal (tanggal, menit Al-Qur’an, Hadits, lainnya; satu baris per tanggal)<textarea class="pkg-field" name="changes" placeholder="2027-01-04 40 25 25"></textarea></label>
    <details class="space-y-2">
        <summary class="cursor-pointer">Rombel per hari atau pos (opsional)</summary>
        <p>Gunakan kelas 7–12 masing-masing sekali. Tanda + menggabungkan kelas, koma memisahkan rombel. Bawaan: 7+8+9,10+11+12.</p>
        <p>Satu aturan per baris. Tanggal mengalahkan hari (monday, tuesday, friday), lalu default. Tambahkan :quran, :hadits atau :other untuk satu pos. Jika rombel berganti, ketiga pos menjadi sesi berurutan dengan batas guru dihitung per sesi. Hanya untuk bulan baru.</p>
        <label class="block">Aturan rombel<textarea rows="4" class="pkg-field" name="group_lines" placeholder="default 7,8,9,10,11,12&#10;monday 7+8,9,10+11+12&#10;2027-01-05:other 7+8+9+10+11+12"></textarea></label>
    </details>
    <details>
        <summary class="cursor-pointer">Tambahan materi PPG (opsional)</summary>
        @forelse($catalog as $item)
            <fieldset class="pkg-card-soft my-2 p-3">
                <legend>{{ \App\Services\KbmEvidence::display($item['title']) }}</legend>
                <div class="flex flex-wrap gap-3">
                    @foreach($grades as $grade)
                        <label><input type="checkbox" name="materials[{{ $grade }}][]" value="{{ $item['id'] }}" class="pkg-check"> {{ strtoupper($grade) }}</label>
                    @endforeach
                </div>
                <label>Pos<select class="pkg-field" name="material_pos[{{ $item['id'] }}]">
                    <option value="">Referensi tanpa nilai</option>
                    @foreach($labels as $key => $title)
                        <option value="{{ $key }}">{{ $title }}</option>
                    @endforeach
                </select></label>
            </fieldset>
        @empty
            <p>Katalog kosong.</p>
        @endforelse
    </details>
    <button class="btn-primary">Buat draf dan pratinjau</button>
</form>
