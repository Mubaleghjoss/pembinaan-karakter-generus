@if(auth()->user()->isAdmin() && auth()->user()->isActive())
    <label class="block text-sm">29 Karakter Luhur
        <select name="karakter_luhur_id" class="w-full px-3 py-2 pkg-field">
            <option value="">Tidak ditautkan</option>
            @if($selected && !$catalog->contains('id', $selected))
                <option value="{{ $selected }}" selected>Karakter nonaktif (ID {{ $selected }})</option>
            @endif
            @foreach($catalog as $entry)
                <option value="{{ $entry->id }}" @selected($selected == $entry->id)>{{ $entry->nomor }}. {{ $entry->nama }}</option>
            @endforeach
        </select>
    </label>
@endif
