<details class="pkg-card p-4 space-y-3">
    <summary class="font-semibold">Pengingat lintas sesi · jatuh tempo atau terlambat: {{ count($reminders) }}</summary>
    <p>Semua sesi 2027 hingga hari ini. Saran berdasarkan nilai terakhir, terpisah dari tugas tersimpan.</p>
    @forelse($reminders as $notice)
        <div class="pkg-card-soft p-3 space-y-2">
            <p>{{ $notice['task'] ? 'Tugas' : 'Saran' }} · {{ $notice['name'] }} · {{ $notice['title'] }} · {{ $notice['label'] }} · {{ $notice['overdue'] ? 'Terlambat' : 'Jatuh tempo hari ini' }} ({{ $notice['due'] }})</p>
            @if($notice['date'])<p>Sesi {{ $notice['date'] }} @if($notice['contacted']) · Sudah didampingi Pamong @endif</p>@endif
            @if($notice['action'])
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
            @endif
        </div>
    @empty
        <p class="pkg-empty-state">Tidak ada pengingat saat ini.</p>
    @endforelse
</details>
