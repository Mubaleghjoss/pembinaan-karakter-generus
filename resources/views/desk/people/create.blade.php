<form action="{{ route('desk.people.store',$filters) }}" method="post" autocomplete="off">
    @csrf
    <div class="box">
        <h3>1 · Identitas dan login</h3>
        <label>Nama lengkap<input name="nama" maxlength="120" required></label>
        <label>Tanggal lahir<input type="date" name="tanggal_lahir" required></label>
        <label>Telepon (opsional)<input type="tel" name="phone" placeholder="08… atau +62…"></label>
        <label>NIS / login Generus<input name="nis" minlength="3" maxlength="20" required></label>
        <small>Login: huruf, angka, titik, garis bawah atau tanda hubung. Kata sandi minimal 8 karakter, maksimal 72 bita.</small>
        <label>Kata sandi Generus<input name="password" type="password" autocomplete="new-password" minlength="8" required></label>
        <label>Ulangi kata sandi Generus<input name="password_confirmation" type="password" autocomplete="new-password" required></label>
    </div>
    <div class="box">
        <h3>2 · Wali</h3>
        <label>Nama wali<input name="nama_wali" maxlength="120" required></label>
        <label>Telepon wali<input type="tel" name="phone_wali" placeholder="08… atau +62…" required></label>
        <label>Login wali (berbeda dari NIS)<input name="ortu_username" minlength="3" maxlength="50" required></label>
        <label>Kata sandi wali (berbeda dari Generus)<input name="ortu_password" type="password" autocomplete="new-password" minlength="8" required></label>
        <label>Ulangi kata sandi wali<input name="ortu_password_confirmation" type="password" autocomplete="new-password" required></label>
    </div>
    <div class="box">
        <h3>3 · Penempatan</h3>
        <label>Kelompok<select name="kelompok" required><option value="">Pilih kelompok</option>
            @foreach($options as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
        </select></label>
        <label>Rombel / kelas sekolah<select name="school_grade" required><option value="">Pilih rombel</option>
            @foreach($grades as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
        </select></label>
        <label>Pamong<select name="pamong_id" required><option value="">Pilih Pamong</option>
            @foreach($pamongs as $pamong)<option value="{{ $pamong->id }}">{{ $pamong->name }} · {{ $pamong->username }}</option>@endforeach
        </select></label>
        <label>Kelompok binaan<select name="kelompok_binaan_id"><option value="">Belum ditentukan</option>
            @foreach($groups as $group)<option value="{{ $group->id }}">{{ $group->nama }} · {{ $group->pamong?->name }}</option>@endforeach
        </select></label>
        <label>Kelas internal<select name="kelas_id"><option value="">Belum ditentukan</option>
            @foreach($classes as $class)<option value="{{ $class->id }}">{{ $class->nama }}</option>@endforeach
        </select></label>
    </div>
    <button>Buat Generus dan akun wali</button>
</form>
