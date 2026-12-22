<details id="pengingat" class="pkg-card p-4 space-y-3" @if($role === 'teacher' || request()->has('window') || $scheduledCount) open @endif>
    <summary class="font-semibold">Pengingat lintas sesi: {{ count($reminders) }} @if($scheduledCount) · Terjadwal hari ini: {{ $scheduledCount }} @endif</summary>
    <p>Sesi 2027 dalam akses Anda, di luar batas periode rekap. Pendampingan bukan konfirmasi selesai oleh guru.</p>
    <form class="pkg-filter-bar" method="get" action="{{ route($base.($section === 'calendar' ? 'index' : 'report')) }}#pengingat">
        @foreach(($filters ?? ['month'=>$month, 'kalender'=>$shared ? 'terbit' : 'saya']) as $key=>$value)
            @if($value !== null)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
        @endforeach
        <label>Tenggat<select class="pkg-field" name="window">
            @foreach(['due'=>'Sampai hari ini','late'=>'Terlambat','today'=>'Hari ini','upcoming'=>'7 hari mendatang','all'=>'Sampai 7 hari ke depan'] as $key=>$label)
                <option value="{{ $key }}" @selected(request('window','due') === $key)>{{ $label }}</option>
            @endforeach
        </select></label>
        <label>Pendampingan<select class="pkg-field" name="state">
            @foreach(['all'=>'Tugas dan saran','pending'=>'Tugas tanpa catatan pendampingan','contacted'=>'Sudah didampingi'] as $key=>$label)
                <option value="{{ $key }}" @selected(request('state','all') === $key)>{{ $label }}</option>
            @endforeach
        </select></label>
        <button class="btn-secondary">Saring pengingat</button>
    </form>
    @forelse($reminders as $notice)
        <div class="pkg-card-soft p-3 space-y-2">
            <h3 class="font-semibold">{{ $notice['name'] }} · {{ $notice['title'] }}</h3>
            <p>{{ $notice['task'] ? 'Tugas' : 'Saran' }} · {{ $notice['label'] }}</p>
            <p>{{ ['late'=>'Terlambat','today'=>'Jatuh tempo hari ini','upcoming'=>'Akan datang'][$notice['timing']] }} · {{ \Carbon\CarbonImmutable::parse($notice['due'])->locale('id')->translatedFormat('j F Y') }}</p>
            @if($notice['scheduled'])<strong>Pengingat terjadwal hari ini</strong>@endif
            @if($notice['date'])
                <a class="underline" href="{{ route($base.'report', ['student'=>$notice['student'],'date'=>$notice['date'],'period'=>'semester']) }}#langkah">Lihat langkah semester</a>
            @endif
            @if($notice['date'])<p>Sesi {{ \Carbon\CarbonImmutable::parse($notice['date'])->locale('id')->translatedFormat('j F Y') }} @if($notice['contacted']) · Sudah didampingi Pamong @endif</p>@endif
            @if($notice['action'])
                <details>
                <summary class="cursor-pointer font-semibold">{{ $notice['action'] === 'complete' ? 'Konfirmasi penyelesaian tugas' : 'Catat pendampingan' }}</summary>
                <form method="post" action="{{ route($base.($notice['action']==='complete' ? 'room' : 'contact'),$notice['lesson']) }}">
                    @csrf @method('PUT')
                    @foreach(['student','target','assessment','task'] as $key)
                        <input type="hidden" name="{{ $key }}" value="{{ $notice[$key] }}">
                    @endforeach
                    @if($notice['action']==='complete')
                        <button class="btn-success" name="action" value="complete">Tandai selesai</button>
                    @else
                        <button class="btn-secondary">Saya sudah mendampingi siswa</button>
                    @endif
                </form>
                </details>
            @endif
        </div>
    @empty
        <p class="pkg-empty-state">Tidak ada pengingat saat ini.</p>
    @endforelse
</details>
