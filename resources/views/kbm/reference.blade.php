<details>
    <summary class="cursor-pointer">{{ $ref ? 'Ubah' : 'Tambah' }} rujukan untuk seluruh target</summary>
    <p>Salin hanya dari sumber resmi yang Anda periksa. Tanpa sumber, biarkan kosong. Sistem tidak memverifikasi isi PDF atau membagi nomor per sesi.</p>
    <form method="post" class="space-y-2" action="{{ route('staff.kbm.draft') }}">
        @csrf
        <input type="hidden" name="from_draft" value="{{ $plan['id'] }}">
        <input type="hidden" name="reference[target]" value="{{ $unit['key'] }}">
        <div class="kb-fields grid gap-3 sm:grid-cols-2">
        <label class="block">Sumber dan edisi<input class="pkg-field block w-full mt-1" required maxlength="160" name="reference[value][source]" value="{{ $ref['source'] ?? '' }}"></label>
        <label class="block">Surat, kitab atau buku<input class="pkg-field block w-full mt-1" required maxlength="100" name="reference[value][context]" value="{{ $ref['context'] ?? '' }}"></label>
        </div>
        <div class="kb-fields grid gap-3 sm:grid-cols-3">
        <label class="block">Jenis<select class="pkg-field block w-full mt-1" required name="reference[value][type]">
            <option value="">Pilih jenis</option>
            @foreach(['ayat','hadits','bab'] as $type)
                <option @selected(($ref['type'] ?? '') === $type) value="{{ $type }}">{{ ucfirst($type) }}</option>
            @endforeach
        </select></label>
        @foreach(['from'=>'Nomor awal','to'=>'Nomor akhir'] as $k=>$label)
            <label class="block">{{ $label }}<input class="pkg-field block w-full mt-1" required type="number" min="1" max="999999" name="reference[value][{{ $k }}]" value="{{ $ref[$k] ?? '' }}"></label>
        @endforeach
        </div>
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
