@if($session['editable'])
    <details>
        <summary class="font-semibold">{{ $session['teacher_key'] ? 'Ganti atau kunci guru' : 'Tambah guru' }}{{ !empty($session['teacher_cleared']) ? ' · Dikosongkan' : '' }}</summary>
        <form class="kb-fields" method="post" action="{{ route('staff.kbm.draft') }}">
            @csrf
            <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
            <input type="hidden" name="pin[slot]" value="{{ $session['slot'] }}">
            <label>Guru pengajar<select class="pkg-field" name="pin[teacher]">
                <option value="">Kembalikan ke otomatis</option>
                @foreach($plan['teachers'] as $teacher)
                    <option value="{{ $teacher['key'] }}" @selected($teacher['key'] === $session['teacher_key'])>{{ $teacher['name'] }} @if(isset($duplicateTeachers[$teacher['name']]))({{ substr($teacher['key'], 0, 6) }}) @endif· {{ $teacherCounts->get($teacher['key'], 0) }} sesi</option>
                @endforeach
            </select></label>
            <button class="btn-primary">Simpan penugasan</button>
        </form>
        @if($session['teacher_key'] && $plan['supports_clear_teacher'])
            <details>
                <summary>Hapus penugasan</summary>
                <form class="space-y-2 py-2" method="post" action="{{ route('staff.kbm.draft') }}" autocomplete="off">
                    @csrf
                    <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
                    <input type="hidden" name="clear_teacher[slot]" value="{{ $session['slot'] }}">
                    <label><input class="pkg-check" type="checkbox" name="confirm_clear" value="1" required> Lepas {{ $session['teacher'] }} dari sesi ini tanpa pengganti otomatis.</label>
                    <button class="btn-secondary text-red-700 dark:text-red-300">Hapus penugasan</button>
                </form>
            </details>
        @endif
    </details>
@else
    <p>Penugasan hanya dapat dibaca.</p>
@endif
