<details>
    <summary class="cursor-pointer">Rujukan resmi untuk seluruh porsi target ini</summary>
    <p>Salin hanya dari sumber resmi yang Anda periksa. Tanpa sumber, biarkan kosong. Sistem tidak memverifikasi isi PDF atau membagi nomor per sesi.</p>
    <form method="post" class="space-y-2" action="{{ route('staff.kbm.draft') }}">
        @csrf
        <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
        <input type="hidden" name="reference[target]" value="{{ $unit['key'] }}">
        <label>Sumber dan edisi<input class="pkg-field" required maxlength="160" name="reference[value][source]" value="{{ $ref['source'] ?? '' }}"></label>
        <label>Surat, kitab atau buku<input class="pkg-field" required maxlength="100" name="reference[value][context]" value="{{ $ref['context'] ?? '' }}"></label>
        <label>Jenis<select class="pkg-field" required name="reference[value][type]">
            <option value="">Pilih jenis</option>
            @foreach(['ayat','hadits','bab'] as $type)
                <option @selected(($ref['type'] ?? '') === $type) value="{{ $type }}">{{ ucfirst($type) }}</option>
            @endforeach
        </select></label>
        @foreach(['from'=>'Nomor awal','to'=>'Nomor akhir'] as $k=>$label)
            <label>{{ $label }}<input class="pkg-field" required type="number" min="1" max="999999" name="reference[value][{{ $k }}]" value="{{ $ref[$k] ?? '' }}"></label>
        @endforeach
        <button class="btn-secondary">Simpan ke draf baru</button>
    </form>
    @if($ref)
        <form method="post" action="{{ route('staff.kbm.draft') }}">
            @csrf
            <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
            <input type="hidden" name="reference[target]" value="{{ $unit['key'] }}">
            <input type="hidden" name="reference[value]" value="">
            <button class="btn-secondary">Hapus rujukan di draf baru</button>
        </form>
    @endif
</details>
