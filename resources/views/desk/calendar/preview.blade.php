<section class="pkg-panel dc-stack" id="preview">
    <h2>Pratinjau {{ $plan['period']['from'] }} – {{ $plan['period']['to'] }} · {{ $plan['published_at'] ? 'Terbit' : 'Draf' }}</h2>
    <p>{{ count($plan['sessions']) }} sesi · Libur: {{ implode(', ', $plan['excluded_dates']) ?: 'tidak ada' }}</p>
    @if($plan['stale'])<p role="alert">Data berubah. Buat salinan baru dan periksa kembali.</p>@endif
    @if($plan['gaps'])
        <details open><summary>{{ count($plan['gaps']) }} kendala penerbitan</summary>
            @foreach($plan['gaps'] as $gap)<p>{{ $gap }}</p>@endforeach
        </details>
    @endif
    @php($editable = $monthly && !$plan['published_at'] && $supported)
    <form class="dc-stack" method="post" action="{{ route('desk.calendar.generate') }}">
        @csrf
        <input type="hidden" name="month" value="{{ $month }}">
        <input type="hidden" name="copy_from" value="{{ $plan['id'] }}">
        @if($editable)<p>Gunakan pin untuk menetapkan guru atau ruang. Kosongkan untuk melepas pin. Simpan sebagai draf baru sebelum menerbitkan.</p>@endif
        @foreach($plan['sessions'] as $sessionRow)
            @php($slotKey = $sessionRow['slot'])
            <article class="pkg-card-soft dc-row">
                <div><strong>{{ $sessionRow['date'] }} · {{ $sessionRow['start_time'] }}–{{ $sessionRow['end_time'] }} · {{ strtoupper($sessionRow['rombel']) }}</strong>
                    <p>{{ $sessionRow['teacher'] ?: 'Belum ada guru' }} · {{ $sessionRow['room']['name'] ?? 'Tanpa ruang' }}</p>
                </div>
                @if($editable && $sessionRow['editable'])
                    <label>Pin guru <select name="pins[{{ $slotKey }}]" class="pkg-field">
                        <option value="">Tanpa pin</option>
                        @foreach($plan['teachers'] as $teacher)
                            <option value="{{ $teacher['key'] }}" @selected(($plan['pins'][$slotKey] ?? '') === $teacher['key'])>{{ $teacher['name'] }}</option>
                        @endforeach
                    </select></label>
                    @if(!empty($plan['rooms']))
                        <label>Pin ruang <select name="room_locks[{{ $slotKey }}]" class="pkg-field"><option value="">Tanpa pin</option>
                            @foreach($plan['rooms'] as $room)<option value="{{ $room['name'] }}" @selected(($plan['room_locks'][$slotKey] ?? '') === $room['name'])>{{ $room['name'] }} ({{ $room['capacity'] }})</option>@endforeach
                        </select></label>
                    @endif
                @endif
            </article>
        @endforeach
        @if($editable)<button class="btn-secondary">Simpan pin sebagai draf baru</button>@endif
    </form>
    @if($plan['publishable'] && $editable)
        <form class="dc-row" method="post" action="{{ route('desk.calendar.publish', $plan['id']) }}">
            @csrf
            <input type="hidden" name="month" value="{{ $month }}">
            <details class="w-full"><summary>Aturan semua sesi baru · otomatis aktif, privat</summary>
                @include('desk.attendance.policy', ['policyRule'=>null,'defaultEnabled'=>true])
            </details>
            <label><input class="pkg-check" name="confirm" type="checkbox" required value="1"> Saya menyetujui draf tersimpan, tanpa perubahan yang belum disimpan.</label>
            <button class="btn-success">Terbitkan jadwal</button>
        </form>
    @endif
</section>
