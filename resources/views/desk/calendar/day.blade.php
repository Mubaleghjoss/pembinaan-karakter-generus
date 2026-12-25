<aside class="pkg-panel dc-stack" id="day" tabindex="-1">
    <div class="dc-row"><h2>{{ $date }}</h2><a href="{{ route('desk.calendar', $context) }}">Tutup</a></div>
    @forelse($days[$date] as $event)
        @php($row = $event['row'])
        <article class="dc-stack">
            <div><small>{{ $types[$event['type']] }} · {{ $event['time'] }} {{ isset($row['end_time']) ? '– '.$row['end_time'] : '' }}</small>
                <h3 class="font-bold">{{ $event['title'] }}</h3>{{ $row['location'] ?? '' }}</div>
            @if(Route::has('desk.event') && ($event['type'] === 'kbm' || (empty($row['cancelled']) && array_intersect(['siswa','pamong'], $row['audiences'] ?? []))))
                <a href="{{ route('desk.event', ['source'=>$event['type'] === 'kbm' ? 'kbm' : 'activity', 'id'=>$row['id']]) }}">Presensi & rekap acara · tutup / buka ulang</a>
                <small>Revisi kembali privat kecuali Anda mencentang PUBLIC lagi.</small>
            @endif
            @if($event['type'] === 'legacy')
                <p>{{ $row['target'] }} · Tepat waktu sampai {{ $row['late'] }} WIB. Berlaku untuk seluruh jadwal lama, bukan aturan per acara.</p>
                <div class="dc-row">
                    <a href="{{ route('attendance-schedule.index', ['legacy'=>1]) }}#jadwal-{{ $row['id'] }}">Kelola jadwal lama</a>
                    <a href="{{ route('attendance-schedule.edit', $row['id']) }}">Ubah seluruh jadwal</a>
                    @if($row['usable'])
                        <a href="{{ route('desk.calendar', ['date'=>$date, 'template'=>$row['id']]) }}#new-activity">Gunakan jam & peserta untuk kegiatan baru</a>
                    @endif
                </div>
            @elseif($event['type'] === 'kbm')
                <div class="dc-row">
                    <a href="{{ route('desk.attendance', ['source'=>'kbm','id'=>$row['id']]) }}">Presensi</a>
                    @if($row['lesson'])<a href="{{ route('staff.kbm.show', $row['lesson']) }}">Jurnal KBM</a>@endif
                </div>
                @if($event['declined'])<p>Guru berhalangan</p>@endif
                @if($revision = $revisions->get($row['lesson']))
                    @foreach($revision['history'] as $entry)
                        <p>Revisi {{ $entry['revision'] }}: {{ $entry['before'] }} → {{ $entry['after'] }} · {{ $entry['reason'] }}</p>
                    @endforeach
                    @if($revision['dates'])
                        <details class="pkg-card-soft"><summary>Revisi sesi</summary>
                            <form method="post" class="dc-stack" action="{{ route('desk.calendar.revise') }}">
                                @csrf
                                <input type="hidden" name="lesson" value="{{ $row['lesson'] }}">
                                <input type="hidden" name="version" value="{{ $revision['version'] }}">
                                <label>Tanggal <select class="pkg-field" name="date">@foreach($revision['dates'] as $option)<option @selected($option === $date)>{{ $option }}</option>@endforeach</select></label>
                                <label>Mulai <input class="pkg-field" name="start_time" type="time" min="18:00" max="22:29" required value="{{ $revision['start_time'] }}"></label>
                                <label>Alasan <input class="pkg-field" name="reason" maxlength="500" required></label>
                                @include('desk.attendance.policy', ['policyRule'=>$eventRules->get('kbm:'.$row['id']), 'defaultEnabled'=>false])
                                <button class="btn-primary">Simpan revisi</button>
                            </form>
                        </details>
                    @endif
                @endif
            @elseif(isset($row['audiences']))
                <p>{{ $row['grade'] ?? 'Semua kelas' }} · {{ implode(', ', $row['audiences']) }}</p>
                @if($row['cancelled'])<strong>Dibatalkan</strong>
                @else
                    @if(array_intersect(['siswa','pamong'], $row['audiences']))
                        <a href="{{ route('desk.attendance', ['source'=>'activity','id'=>$row['id']]) }}">Presensi kegiatan</a>
                    @endif
                    <details class="pkg-card-soft"><summary>Ubah kegiatan</summary>@include('desk.calendar.activity', ['activity'=>$row])</details>
                    <details class="pkg-card-soft"><summary>Batalkan kegiatan</summary>
                        <form action="{{ route('desk.calendar.update', $row['id']) }}" method="post">
                            @csrf @method('PUT')
                            <input type="hidden" name="revision" value="{{ $row['revision'] }}">
                            <button class="btn-danger" name="cancel" value="1">Ya, batalkan</button>
                        </form>
                    </details>
                @endif
                <details><summary>Riwayat kegiatan</summary>
                    @foreach($history->get($row['id'], []) as $entry)
                        <p>Versi {{ $entry['revision'] }} · {{ $entry['title'] }} · {{ $entry['date'] }} {{ $entry['start_time'] }}–{{ $entry['end_time'] }} · {{ $entry['location'] }} {{ $entry['cancelled'] ? 'Dibatalkan' : '' }}</p>
                    @endforeach
                </details>
            @endif
        </article>
    @empty <p class="pkg-empty-state">Tidak ada agenda yang sesuai.</p> @endforelse
    @foreach($duties as $slot)
        <article class="dc-stack">
            <h3>Pengganti {{ $slot['name'] }} · {{ $slot['rombel'] }} {{ $slot['start_time'] }} ({{ $slot['role'] }})</h3>
            <p>{{ $slot['reason'] }}</p>
            @if($slot['choices'])
                <form method="post" class="dc-stack" action="{{ route('desk.calendar.replace') }}">
                    @csrf
                    <input type="hidden" name="day" value="{{ $date }}">
                    <input type="hidden" name="assignment_id" value="{{ $slot['assignment_id'] }}">
                    <label>Saran guru <select name="teacher" required class="pkg-field"><option value="">Pilih pengganti</option>
                        @foreach($slot['choices'] as $choice)<option value="{{ $choice['teacher'] }}">{{ $choice['name'] }} · beban {{ $choice['load'] }}/{{ $choice['limit'] ?: 'tanpa batas' }}</option>@endforeach
                    </select></label>
                    <button class="btn-primary">Terapkan pengganti</button>
                </form>
            @else <p>Belum ada pengganti yang tersedia.</p> @endif
        </article>
    @endforeach
    <details class="pkg-card-soft" id="new-activity" open><summary>Tambah kegiatan</summary>
        @if($defaults)
            <p>Jam buka, batas dan peserta diambil dari jadwal lama. Jadwal lama tetap aktif. Untuk mengubah jadwal tersebut, jangan buat kegiatan kedua. <a href="{{ route('desk.calendar', compact('date')) }}#new-activity">Atur ulang</a></p>
        @endif
        @include('desk.calendar.activity', ['activity'=>null])
        <p class="mt-4">Khusus pemindai lama: <a href="{{ route('attendance-schedule.create', ['legacy'=>1]) }}">Buat jadwal lama tanpa acara</a>.</p>
    </details>
</aside>
