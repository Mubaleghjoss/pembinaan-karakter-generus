<form method="post" class="dc-stack" action="{{ $activity ? route('desk.calendar.update', $activity['id']) : route('desk.calendar.create') }}">
    @csrf
    @if($activity)
        @method('PUT')
        <input type="hidden" name="revision" value="{{ $activity['revision'] }}">
    @endif
    <label>Jenis <select name="type" class="pkg-field">
        @foreach(['pkg_monthly','extra_activity'] as $kind)<option value="{{ $kind }}" @selected(($activity['type'] ?? '') === $kind)>{{ $types[$kind] }}</option>@endforeach
    </select></label>
    <label>Judul <input class="pkg-field" name="title" maxlength="120" required value="{{ $activity['title'] ?? '' }}"></label>
    <label>Lokasi <input class="pkg-field" name="location" maxlength="160" value="{{ $activity['location'] ?? '' }}"></label>
    <label>Tanggal <input class="pkg-field" type="date" name="date" required value="{{ $activity['date'] ?? $date }}"></label>
    <div class="dc-row">
        <label>Mulai <input class="pkg-field" type="time" name="start_time" required value="{{ $activity['start_time'] ?? $defaults['start_time'] ?? '19:30' }}"></label>
        <label>Selesai <input class="pkg-field" type="time" name="end_time" required value="{{ $activity['end_time'] ?? $defaults['end_time'] ?? '21:00' }}"></label>
    </div>
    <label>Kelas <select class="pkg-field" name="grade"><option value="">Semua kelas</option>
        @foreach($grades as $grade)<option value="{{ $grade }}" @selected(($activity['grade'] ?? '') === $grade)>{{ strtoupper(str_replace('_',' ', $grade)) }}</option>@endforeach
    </select></label>
    <fieldset><legend>Peserta (batas kelas hanya untuk Generus, Ortu dan Pamong)</legend>
        <div class="dc-row">
            @foreach(['siswa'=>'Generus','ortu'=>'Ortu','pamong'=>'Pamong','guru'=>'Guru','admin'=>'Admin','pengurus'=>'Pengurus'] as $key => $label)
                <label><input class="pkg-check" type="checkbox" name="audiences[]" value="{{ $key }}" @checked(in_array($key, $activity['audiences'] ?? $defaults['audiences'] ?? ['siswa','pamong']))> {{ $label }}</label>
            @endforeach
        </div>
    </fieldset>
    @if(!$activity)
        <fieldset class="dc-stack"><legend>Pengulangan</legend>
            <label>Pola <select class="pkg-field" name="repeat"><option value="once">Sekali</option><option value="weekly">Mingguan</option><option value="monthly">Bulanan</option></select></label>
            <label>Sampai (hanya berulang) <input class="pkg-field" type="date" name="repeat_until"></label>
            <fieldset class="dc-row"><legend>Hari (hanya mingguan)</legend>
                @foreach(['Sen','Sel','Rab','Kam','Jum','Sab','Min'] as $i=>$weekday)
                    <label><input type="checkbox" class="pkg-check" name="weekdays[]" value="{{ $i+1 }}"> {{ $weekday }}</label>
                @endforeach
            </fieldset>
            <label>Tanggal (hanya bulanan) <input class="pkg-field" type="number" min="1" max="31" name="monthday"></label>
            <p>Tanggal di atas adalah awal rentang. Tanggal yang tidak ada dilewati. Maksimal 52 acara dalam 366 hari. Periksa pratinjau sebelum menyimpan rangkaian.</p>
        </fieldset>
    @endif
    @include('desk.attendance.policy', ['policyRule'=>$activity ? $eventRules->get('activity:'.$activity['id']) : ($defaults ? (object)($defaults + ['enabled'=>true,'is_public'=>false]) : null), 'defaultEnabled'=>!$activity])
    <p>Kegiatan langsung terlihat oleh peserta yang dipilih setelah disimpan. Akses publik terpisah.</p>
    <button class="btn-primary">{{ $activity ? 'Simpan kegiatan' : 'Simpan sekali / pratinjau rangkaian' }}</button>
</form>
