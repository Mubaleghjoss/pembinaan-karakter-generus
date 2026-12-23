<section class="pkg-panel dc-stack" id="planner">
    <h2>Rencana KBM · {{ $month }}</h2>
    @if($supported)
        <form class="dc-row" action="{{ route('desk.calendar.generate') }}" method="post">
            @csrf
            <input type="hidden" name="month" value="{{ $month }}">
            <button class="btn-primary">Buat draf cepat</button>
            <span>Senin, Selasa, Jumat · 19.30 WIB · otomatis tanpa pengecualian</span>
        </form>
        <details class="pkg-card-soft" id="advanced">
            <summary>Pengaturan lanjutan dan libur</summary>
            <form method="post" action="{{ route('desk.calendar.generate') }}" class="dc-stack">
                @csrf
                <input type="hidden" name="advanced" value="1">
                <input type="hidden" name="month" value="{{ $month }}">
                <p>Buat draf baru. Pin tidak dibawa saat mengatur ulang. Pilih jam khusus bila berbeda dari jam umum.</p>
                <div class="dc-row">
                    <label>Penempatan <select name="mode" class="pkg-field"><option value="automatic">Otomatis</option><option value="manual" @selected(($plan['mode'] ?? '') === 'manual')>Manual</option></select></label>
                    <label>Jam umum <input class="pkg-field" type="time" name="start_time" min="18:00" max="22:29" required value="{{ $plan['start_time'] ?? '19:30' }}"></label>
                    @foreach($nights as $key => $label)
                        <div><label><input class="pkg-check" type="checkbox" name="weekdays[]" value="{{ $key }}" @checked(in_array($key, $plan['weekdays'] ?? array_keys($nights)))> {{ $label }}</label>
                        <input aria-label="Jam khusus {{ $label }}" class="pkg-field" type="time" min="18:00" max="22:29" name="times[{{ $key }}]" value="{{ $plan['times'][$key] ?? '' }}"></div>
                    @endforeach
                </div>
                <fieldset><legend>Durasi (total 90 menit)</legend><div class="dc-row">
                    @foreach(['quran'=>'Al-Qur’an','hadits'=>'Hadits','other'=>'Lainnya'] as $key => $label)
                        <label>{{ $label }} <input class="pkg-field" type="number" name="minutes[{{ $key }}]" min="1" max="88" required value="{{ $plan['minutes'][$key] ?? 30 }}"></label>
                    @endforeach
                </div></fieldset>
                <div class="dc-row">
                    <label>Rombel (gabung dengan +, pisahkan dengan koma) <input class="pkg-field" name="groups[default]" maxlength="32" required value="{{ $plan['groups']['default'] ?? '7+8+9,10+11+12' }}"></label>
                    <label>Kapasitas umum <input class="pkg-field" type="number" name="capacity" min="1" max="1000" value="{{ $plan['capacity'] ?? '' }}"></label>
                </div>
                <details><summary>Daftar ruang untuk pin</summary>
                    @for($i=0; $i<max(6, count($plan['rooms'] ?? [])); $i++)
                        <div class="dc-row">
                            <label>Ruang {{ $i+1 }} <input class="pkg-field" name="rooms[{{ $i }}][name]" maxlength="60" value="{{ $plan['rooms'][$i]['name'] ?? '' }}"></label>
                            <label>Kapasitas <input class="pkg-field" type="number" name="rooms[{{ $i }}][capacity]" min="1" max="1000" value="{{ $plan['rooms'][$i]['capacity'] ?? '' }}"></label>
                        </div>
                    @endfor
                </details>
                <fieldset><legend>Libur KBM · kecualikan tanggal dari draf bulan ini</legend>
                    <div class="dc-days">
                        @foreach($days as $day => $items)
                            <label><input type="checkbox" class="pkg-check" name="excluded_dates[]" value="{{ $day }}" @checked(in_array($day, $excluded))> {{ substr($day,-2) }}</label>
                        @endforeach
                    </div>
                </fieldset>
                <button class="btn-primary">Buat draf lanjutan</button>
            </form>
        </details>
    @else <p>Penjadwalan, penggantian, dan revisi tersedia Desember 2026–Desember 2027.</p> @endif
    <details class="pkg-card-soft" id="history" @if($plans['page'] > 1) open @endif><summary>Riwayat rencana saya · halaman {{ $plans['page'] }}</summary>
        <div class="dc-stack">
            @forelse($plans['records'] as $record)
                <div class="dc-row">
                    <a href="{{ route('desk.calendar', ['month'=>substr($record['period']['from'],0,7),'plan'=>$record['id']]) }}#preview">{{ $record['period']['from'] }} – {{ $record['period']['to'] }} · {{ $record['published_at'] ? 'Terbit' : 'Draf' }} · {{ $record['created_at'] }}</a>
                    @if($supported)
                        <form method="post" action="{{ route('desk.calendar.generate') }}">
                            @csrf
                            <input type="hidden" name="month" value="{{ $month }}">
                            <button class="btn-secondary" name="copy_from" value="{{ $record['id'] }}">Salin ke {{ $month }}</button>
                        </form>
                    @endif
                </div>
            @empty <p>Belum ada rencana.</p> @endforelse
            <p>Untuk periode berbeda, pin dan tanggal libur tidak ikut disalin.</p>
            <div class="dc-row">
                @if($plans['page'] > 1)<a href="{{ route('desk.calendar', ['page'=>$plans['page']-1]+$context) }}#history">Lebih baru</a>@endif
                @if($plans['more'])<a href="{{ route('desk.calendar', ['page'=>$plans['page']+1]+$context) }}#history">Lebih lama</a>@endif
            </div>
        </div>
    </details>
</section>
