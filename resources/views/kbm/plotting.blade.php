<section id="plotting" class="pkg-card space-y-3 p-4">
    <h2 class="font-bold">Plotting guru · Semester {{ $plan['semester'] }}</h2>
    <p>Ganti atau kunci guru pada draf baru. Draf lama tetap tersimpan dan jadwal tidak langsung terbit.</p>
    <a class="btn-secondary" href="{{ route('staff.kbm.balance', $plan['id']) }}">Matriks & simulasi pemerataan beban</a>
    <details>
        <summary class="cursor-pointer">Beban mengajar · {{ count($plan['teachers']) }} guru tersedia</summary>
        <ul class="space-y-2 py-2">
            @foreach($plan['teachers'] as $teacher)
                <li><strong>{{ $teacher['name'] }} ({{ substr($teacher['key'], 0, 6) }}) · {{ $teacherCounts->get($teacher['key'], 0) }} sesi</strong>
                    <br>{{ implode(', ', $teacher['levels'] ?? []) }} · {{ implode(', ', $teacher['nights'] ?? []) }} · batas per bulan: {{ $teacher['limit'] ?: 'bebas' }}
                </li>
            @endforeach
        </ul>
    </details>
    <ul class="max-h-96 space-y-2 overflow-y-auto" aria-label="Penugasan per sesi">
        @foreach($plan['sessions'] as $session)
            <li id="slot-{{ $session['slot'] }}" class="pkg-card-soft scroll-mt-24 space-y-2 p-3 target:ring-2 target:ring-blue-500">
                <strong>{{ $session['date'] }} · {{ $session['start_time'] }} · {{ strtoupper($session['rombel']) }}</strong>
                <p>{{ $session['teacher'] ?? 'Belum ada guru' }}
                    @if($session['teacher_key']) ({{ substr($session['teacher_key'], 0, 6) }}) @endif
                    @if(!$session['editable']) · Hanya baca
                    @elseif(!empty($session['teacher_cleared'])) · Dikosongkan
                    @elseif(isset($plan['pins'][$session['slot']])) · Dikunci
                    @else · Otomatis
                    @endif
                </p>
                @if($session['editable'])
                    <details>
                        <summary class="cursor-pointer font-bold">{{ $session['teacher_key'] ? 'Ganti atau kunci guru' : 'Tambah guru' }}</summary>
                        <form class="space-y-2 py-2" method="post" action="{{ route('staff.kbm.draft') }}">
                            @csrf
                            <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
                            <input type="hidden" name="pin[slot]" value="{{ $session['slot'] }}">
                            <label>Guru<select class="pkg-field" name="pin[teacher]">
                                <option value="">Kembalikan ke otomatis</option>
                                @foreach($plan['teachers'] as $teacher)
                                    <option value="{{ $teacher['key'] }}" @selected($teacher['key'] === $session['teacher_key'])>{{ $teacher['name'] }} ({{ substr($teacher['key'], 0, 6) }}) · {{ $teacherCounts->get($teacher['key'], 0) }} sesi</option>
                                @endforeach
                            </select></label>
                            <button class="btn-primary">Simpan penugasan</button>
                        </form>
                        @if($session['teacher_key'] && $plan['supports_clear_teacher'])
                            <form class="space-y-2 py-2" method="post" action="{{ route('staff.kbm.draft') }}" autocomplete="off">
                                @csrf
                                <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
                                <input type="hidden" name="clear_teacher[slot]" value="{{ $session['slot'] }}">
                                <label class="block"><input class="pkg-check" type="checkbox" name="confirm_clear" value="1" required> Saya ingin menghapus penugasan {{ $session['teacher'] }} dan membiarkan sesi ini kosong tanpa pengganti otomatis.</label>
                                <button class="btn-secondary text-red-700">Hapus penugasan</button>
                            </form>
                        @endif
                    </details>
                @endif
            </li>
        @endforeach
    </ul>
</section>
