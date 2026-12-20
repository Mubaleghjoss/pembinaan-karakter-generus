<section class="pkg-card p-4">@include('kbm.slot', ['row' => $lesson])</section>
<section class="pkg-card space-y-3 p-4">
    <h2 class="font-bold">Jurnal pribadi</h2>
    @if($lesson['can_submit'])
        <form autocomplete="off" class="space-y-3" method="post" action="{{ route($base.'journal', $id) }}">
            @csrf @method('PUT')
            @if($role === 'guru')
                <label>Pelaksanaan<select class="pkg-field" name="realization_status" required>
                    <option value="">Pilih status</option>
                    @foreach(['terlaksana','sebagian','tidak_terlaksana'] as $status)
                        <option value="{{ $status }}" @selected(($lesson['journal']['realization_status'] ?? null) === $status)>{{ ucfirst(str_replace('_',' ', $status)) }}</option>
                    @endforeach
                </select></label>
            @endif
            @foreach($fields as $field => $label)
                <label class="block">{{ $label }}<textarea class="pkg-field" name="{{ $field }}" maxlength="2000" @required(!in_array($field, ['obstacles','follow_up']))>{{ html_entity_decode($lesson['journal'][$field] ?? '', ENT_QUOTES | ENT_HTML5) }}</textarea></label>
            @endforeach
            <button class="btn-primary">{{ $lesson['journal'] ? 'Perbarui jurnal' : 'Simpan jurnal' }}</button>
        </form>
    @else
        <p>Jurnal tersedia setelah sesi terhubung dan selesai. Muat ulang saat waktunya tiba.</p>
    @endif
</section>
@if($report)
    @include('kbm.report', ['metrics' => $report['metrics'], 'write' => $report['can_write']])
@else
    <p class="pkg-empty-state">Ruang dan perkembangan belum tersedia.</p>
@endif
