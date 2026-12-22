@php
    $editing = $role === 'admin' && $plan['status'] === 'draft';
    $sessions = collect($plan['sessions']);
    $duplicateTeachers = collect($plan['teachers'] ?? [])->countBy('name')->filter(fn($n) => $n > 1);
    $emptySlots = $sessions->filter(fn($s) => empty($s['teacher_key']) && empty($s['teacher']));
@endphp
<section class="pkg-card space-y-3 p-4">
    <h2 class="font-bold">Semester {{ $plan['semester'] }} · {{ $plan['status'] === 'published' ? 'Terbit' : 'Draf' }}</h2>
    <p>{{ count($teacherCounts) }} guru bertugas · {{ $assigned }} sesi terisi · {{ $sessions->count() - $assigned }} sesi kosong</p>
    @if($editing)
        <p class="font-semibold">Langkah 6 dari 6 · Periksa & terbitkan</p>
        <progress class="w-full" max="6" value="6" aria-label="Tahap penyusunan semester"></progress>
        <ul class="space-y-1 text-sm" aria-label="Checklist siap terbitkan">
            <li>{{ $sessions->isNotEmpty() ? '✅' : '⬜' }} Minimal 1 sesi dibuat ({{ $sessions->count() }} sesi)</li>
            <li>{{ $sessions->isNotEmpty() && $emptySlots->isEmpty() ? '✅' : '⬜' }} Semua sesi memiliki guru utama @if($emptySlots->isNotEmpty())<a class="underline" href="#plotting">({{ $emptySlots->count() }} sesi kosong)</a>@endif</li>
            <li>{{ empty($plan['gaps']) ? '✅' : '⬜' }} Tidak ada kendala atau bentrok jadwal</li>
            <li>{{ empty($plan['coverage']['needs_review']) ? '✅' : '⚠️' }} Cakupan kurikulum {{ empty($plan['coverage']['needs_review']) ? 'siap' : 'perlu ditinjau' }}</li>
        </ul>
        <p>Periksa kelas dan ruang, lengkapi guru, lalu tinjau materi. Setiap perubahan membuat draf baru, bukan langsung menerbitkan jadwal.</p>
        @if(!$plan['publishable'])<p class="font-semibold">Jadwal belum bisa diterbitkan. Periksa kendala di bawah.</p>@endif
    @elseif($plan['status'] === 'published')
        <p class="text-sm font-semibold">✅ Jadwal sudah terbit. Guru dapat melihat jadwal dan mengisi jurnal pada setiap sesi.</p>
    @endif
    @if($role === 'admin')
        <nav aria-label="Alat akademik" class="flex flex-wrap gap-3">
            @if($editing)<a class="btn-primary" href="{{ route('staff.kbm.balance', $plan['id']) }}">Matriks & pemerataan guru</a>@endif
            <a class="btn-secondary" href="{{ route('staff.kbm.rpp', $plan['id']) }}">RPP per pertemuan</a>
        </nav>
    @endif
    <details>
        <summary>Pengaturan semester & hari libur</summary>
        <p>Libur: {{ collect($plan['excluded_dates'])->map(fn($d) => \Illuminate\Support\Carbon::parse($d)->locale('id')->isoFormat('D MMM YYYY'))->join(', ') ?: 'Tidak ada' }}</p>
        @foreach($plan['groups'] ?? [] as $scope => $groups)
            <p>{{ $scope === 'default' ? 'Kelas reguler' : str_replace(':', ' · ', $scope) }}: {{ $groups }}</p>
        @endforeach
        @if($editing)
            <form class="mt-3" method="post" action="{{ route('staff.kbm.draft') }}">
                @csrf
                <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
                <button class="btn-secondary">Susun ulang dengan kunci tersimpan</button>
            </form>
        @endif
    </details>
</section>
@if($plan['gaps']) @include('kbm.issues') @endif
<details class="pkg-card p-4">
    <summary class="font-bold">Cakupan kurikulum · {{ $plan['coverage']['needs_review'] ? 'Perlu ditinjau' : 'Lihat per kelas' }}</summary>
    @include('kbm.coverage', ['coverage' => $plan['coverage']])
</details>
<section id="plotting" class="pkg-card space-y-3 p-4">
    <h2 class="font-bold">{{ $editing ? 'Plotting guru & jadwal kelas' : 'Jadwal kelas' }}</h2>
    @if($editing)
        <details>
            <summary>Beban mengajar · {{ count($plan['teachers']) }} guru tersedia</summary>
            <ul class="space-y-2">
                @foreach($plan['teachers'] as $teacher)
                    <li class="pkg-card-soft p-3"><strong>{{ $teacher['name'] }} · {{ $teacherCounts->get($teacher['key'], 0) }} sesi</strong>
                        <p>{{ strtoupper(implode(', ', $teacher['levels'] ?? [])) }} · {{ collect($teacher['nights'] ?? [])->map(fn($n) => ['monday'=>'Senin','tuesday'=>'Selasa','friday'=>'Jumat'][$n] ?? $n)->join(', ') }} · Batas bulanan: {{ $teacher['limit'] ?: 'Tidak dibatasi' }}</p>
                    </li>
                @endforeach
            </ul>
        </details>
        @if($emptySlots->isNotEmpty())
            <details><summary>Belum ada guru ({{ $emptySlots->count() }})</summary>
                <ul class="kb-issues">@foreach($emptySlots as $s)
                    <li><a class="underline" href="#slot-{{ $s['slot'] }}">{{ \Illuminate\Support\Carbon::parse($s['date'])->locale('id')->isoFormat('D MMMM') }} · {{ strtoupper($s['rombel']) }} · {{ $s['start_time'] }}</a></li>
                @endforeach</ul>
            </details>
        @endif
    @endif
    <p>Pilih bulan, lalu buka satu sesi. @if($editing)Ganti atau kunci guru pada sesi terisi, atau pilih <strong>Tambah guru</strong> pada sesi kosong.@endif</p>
    @forelse($sessions->groupBy(fn($s) => substr($s['date'],0,7))->sortKeys() as $month => $rows)
        <details class="pkg-card-soft p-3" @if($loop->first) open @endif>
            <summary class="font-bold">{{ \Illuminate\Support\Carbon::parse($month.'-01')->locale('id')->isoFormat('MMMM YYYY') }} · {{ $rows->count() }} sesi</summary>
            @foreach($rows as $row)
                <details id="slot-{{ $row['slot'] }}">
                    <summary><span class="kb-session"><strong>{{ \Illuminate\Support\Carbon::parse($row['date'])->locale('id')->isoFormat('ddd, D MMM') }} · {{ strtoupper(str_replace('_',' ',$row['rombel'])) }}</strong>
                        <span>{{ $row['start_time'] }}–{{ $row['end_time'] }} · {{ $row['teacher'] ?? 'Belum ada guru' }} · {{ $row['room']['name'] ?? 'Tanpa ruang' }}</span></span></summary>
                    @include('kbm.slot')
                </details>
            @endforeach
        </details>
    @empty
        <p>Belum ada sesi.</p>
    @endforelse
</section>
@if($plan['publishable'])
    <form method="post" action="{{ route('staff.kbm.release', $plan['id']) }}" class="pkg-card space-y-3 p-4" autocomplete="off">
        @csrf
        <h2 class="font-bold">Terbitkan satu kali untuk semester ini</h2>
        <label class="block"><input class="pkg-check" type="checkbox" name="confirm" value="1" required> Saya sudah memeriksa seluruh jadwal, guru dan materi.</label>
        <button class="btn-success">Terbitkan jadwal</button>
    </form>
@endif
