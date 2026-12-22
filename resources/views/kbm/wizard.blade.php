<form class="pkg-panel space-y-4 p-4" method="post" action="{{ route('staff.kbm.draft') }}" autocomplete="off">
    @csrf
    <header class="space-y-2">
        <h2 class="text-xl font-bold">Susun draf SMP dan SMA</h2>
        <p>KBM setiap Senin, Selasa, dan Jumat. Draf belum diterbitkan.</p>
    </header>
    <fieldset class="pkg-card-soft min-w-0 space-y-3 p-3">
        <legend class="font-bold">1. Tentukan waktu belajar</legend>
        <div class="grid gap-3 sm:grid-cols-2">
            <label>Semester<select class="pkg-field" name="semester">
                <option value="2" @selected(old('semester', '2') == '2')>2 · Januari–Juni</option>
                <option value="1" @selected(old('semester', '2') == '1')>1 · Juli–Desember</option>
            </select></label>
            <label>Mulai (WIB)<input class="pkg-field" type="time" min="18:00" max="22:29" name="start_time" value="{{ old('start_time', '19:30') }}" required></label>
        </div>
        <fieldset class="min-w-0">
            <legend class="font-semibold">Pembagian menit · total wajib 90</legend>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach($labels as $key => $title)
                    <label>{{ $title }}<input class="pkg-field" type="number" name="minutes[{{ $key }}]" value="{{ old('minutes.'.$key, 30) }}" min="1" max="88" required></label>
                @endforeach
            </div>
        </fieldset>
    </fieldset>
    <section class="space-y-3">
        <h3 class="font-bold">2. Sesuaikan jadwal dan materi (opsional)</h3>
        <details class="pkg-card-soft space-y-2 p-3" @if(old('holidays') || old('changes')) open @endif>
            <summary class="cursor-pointer font-semibold">Hari libur dan perubahan durasi</summary>
            <p>Tulis satu tanggal per baris dengan urutan tahun-bulan-hari.</p>
            <label>Hari libur<textarea class="pkg-field" name="holidays" placeholder="2027-01-01">{{ old('holidays') }}</textarea></label>
            <label>Perubahan per tanggal (tanggal, menit Al-Qur’an, Hadits, lainnya)<textarea class="pkg-field" name="changes" placeholder="2027-01-04 40 25 25">{{ old('changes') }}</textarea></label>
        </details>
        <details class="pkg-card-soft space-y-2 p-3" @if(old('capacity') || old('room_lines')) open @endif>
            <summary class="cursor-pointer font-semibold">Ruang dan kapasitas</summary>
            <label>Kapasitas tiap ruang (siswa aktif)<input class="pkg-field" type="number" min="1" max="1000" name="capacity" value="{{ old('capacity') }}"></label>
            <label>Daftar ruang (satu nama dan kapasitas per baris)<textarea name="room_lines" class="pkg-field" placeholder="Aula 40&#10;Ruang Barat 20">{{ old('room_lines') }}</textarea></label>
            <p>Setiap rombel paralel mendapat ruang berbeda. Jika batas kapasitas di atas lebih kecil, batas itu tetap berlaku.</p>
        </details>
        <details class="pkg-card-soft space-y-2 p-3" @if(old('group_lines')) open @endif>
            <summary class="cursor-pointer font-semibold">Rombel per hari atau pos</summary>
            <p>Hanya untuk bulan baru. Gunakan kelas 7–12 masing-masing sekali. Tanda + menggabungkan kelas, koma memisahkan rombel. Bawaan: 7+8+9,10+11+12.</p>
            <p>Tulis satu aturan per baris. Aturan tanggal lebih diutamakan daripada hari, lalu aturan umum. Jika rombel berganti, ketiga pos menjadi sesi berurutan dengan batas guru dihitung per sesi.</p>
            <details>
                <summary class="cursor-pointer underline">Panduan penulisan aturan</summary>
                <p>Awali dengan tanggal, hari (monday untuk Senin, tuesday untuk Selasa, friday untuk Jumat), atau default untuk aturan umum. Tambahkan :quran, :hadits atau :other untuk satu pos saja.</p>
            </details>
            <label>Aturan rombel<textarea rows="4" class="pkg-field" name="group_lines" placeholder="default 7,8,9,10,11,12&#10;monday 7+8,9,10+11+12&#10;2027-01-05:other 7+8+9+10+11+12">{{ old('group_lines') }}</textarea></label>
        </details>
        <details class="pkg-card-soft space-y-2 p-3" @if(old('materials')) open @endif>
            <summary class="cursor-pointer font-semibold">Tambahan materi PPG</summary>
            @forelse($catalog as $item)
                <fieldset class="pkg-card min-w-0 space-y-2 p-3">
                    <legend>{{ \App\Services\KbmEvidence::display($item['title']) }}</legend>
                    <div class="flex flex-wrap gap-3">
                        @foreach($grades as $grade)
                            <label class="py-2"><input type="checkbox" name="materials[{{ $grade }}][]" value="{{ $item['id'] }}" class="pkg-check" @checked(in_array($item['id'], (array) old('materials.'.$grade, [])))> {{ strtoupper(str_replace('_', ' ', $grade)) }}</label>
                        @endforeach
                    </div>
                    <label>Pos<select class="pkg-field" name="material_pos[{{ $item['id'] }}]">
                        <option value="">Referensi tanpa nilai</option>
                        @foreach($labels as $key => $title)
                            <option value="{{ $key }}" @selected(old('material_pos.'.$item['id']) === $key)>{{ $title }}</option>
                        @endforeach
                    </select></label>
                </fieldset>
            @empty
                <p>Katalog kosong.</p>
            @endforelse
        </details>
    </section>
    <section class="space-y-3">
        <h3 class="font-bold">3. Buat pratinjau</h3>
        <p>Periksa jadwal guru, hari libur, dan saran ruang. Lengkapi rujukan sebelum menerbitkan.</p>
        <button class="btn-primary w-full sm:w-auto">Buat draf dan pratinjau</button>
    </section>
</form>
