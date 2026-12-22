<details class="pkg-card-soft space-y-2 p-3" @if($materialError || old('materials') || array_filter((array) old('material_pos', []))) open @endif>
    <summary class="cursor-pointer font-semibold">Tambahan materi PPG</summary>
    @forelse($catalog as $item)
        <fieldset class="pkg-card min-w-0 space-y-2 p-3">
            <legend>{{ \App\Services\KbmEvidence::display($item['title']) }}</legend>
            <div class="flex flex-wrap gap-3">
                @foreach($grades as $grade)
                    <label class="py-2"><input type="checkbox" name="materials[{{ $grade }}][]" value="{{ $item['id'] }}" class="pkg-check" @checked(in_array($item['id'], (array) old('materials.'.$grade, [])))> {{ strtoupper(str_replace('_', ' ', $grade)) }}</label>
                @endforeach
            </div>
            <label>Pos<select class="pkg-field" name="material_pos[{{ $item['id'] }}]">
                <option value="">Referensi tanpa nilai</option>
                @foreach($labels as $key => $title)
                    <option value="{{ $key }}" @selected(old('material_pos.'.$item['id']) === $key)>{{ $title }}</option>
                @endforeach
            </select></label>
        </fieldset>
    @empty
        <p>Katalog kosong.</p>
    @endforelse
</details>
