<details class="pkg-card-soft space-y-2 p-3" @if($roomError || old('capacity') || old('room_lines')) open @endif>
    <summary class="cursor-pointer font-semibold">Ruang dan kapasitas</summary>
    <label>Kapasitas tiap ruang (siswa aktif)<input class="pkg-field" type="number" min="1" max="1000" name="capacity" value="{{ old('capacity') }}"></label>
    <label>Daftar ruang (satu nama dan kapasitas per baris)<textarea name="room_lines" maxlength="5000" class="pkg-field" placeholder="Aula 40&#10;Ruang Barat 20">{{ old('room_lines') }}</textarea></label>
    <p>Setiap rombel paralel mendapat ruang berbeda. Jika batas kapasitas di atas lebih kecil, batas itu tetap berlaku.</p>
</details>
<details class="pkg-card-soft space-y-2 p-3" @if($groupError || old('group_lines')) open @endif>
    <summary class="cursor-pointer font-semibold">Rombel per hari atau pos</summary>
    <p>Hanya untuk bulan baru. Gunakan kelas 7–12 masing-masing sekali. Tanda + menggabungkan kelas, koma memisahkan rombel. Bawaan: 7+8+9,10+11+12.</p>
    <p>Tulis satu aturan per baris. Aturan tanggal lebih diutamakan daripada hari, lalu aturan umum. Jika rombel berganti, ketiga pos menjadi sesi berurutan dengan batas guru dihitung per sesi.</p>
    <details>
        <summary class="cursor-pointer underline">Panduan penulisan aturan</summary>
        <p>Awali dengan tanggal, hari (monday untuk Senin, tuesday untuk Selasa, friday untuk Jumat), atau default untuk aturan umum. Tambahkan :quran, :hadits atau :other untuk satu pos saja.</p>
    </details>
    <label>Aturan rombel<textarea rows="4" maxlength="16000" class="pkg-field" name="group_lines" placeholder="default 7,8,9,10,11,12&#10;monday 7+8,9,10+11+12&#10;2027-01-05:other 7+8+9+10+11+12">{{ old('group_lines') }}</textarea></label>
</details>
