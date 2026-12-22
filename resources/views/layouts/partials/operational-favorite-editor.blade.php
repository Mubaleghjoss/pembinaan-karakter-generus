@php
    $choices = collect($favoriteConfig['available_items'])->keyBy('key');
    $orderedKeys = collect($favoriteConfig['selected_keys'])->merge($choices->keys())->unique();
    $favoriteError = $errors->first('favorites') ?: $errors->first('favorites.*');
@endphp
<details class="mt-2 text-sm" @if($favoriteError) open @endif>
    <summary class="cursor-pointer py-2 font-bold text-teal-700 dark:text-teal-300">Atur Favorit</summary>
    @if($favoriteError)<p role="alert" class="text-red-600">{{ $favoriteError }}</p>@endif
    <form method="POST" action="{{ $favoriteConfig['update_url'] }}" class="space-y-3">
        @csrf
        @method('PUT')
        <input type="hidden" name="favorites_present" value="1">
        <p>Pilih {{ $favoriteConfig['min'] }}–{{ $favoriteConfig['max'] }} menu. Urutan mengikuti daftar ini.</p>
        <ul class="max-h-72 overflow-y-auto divide-y dark:divide-gray-700">
            @foreach($orderedKeys as $key)
                <li class="flex items-center gap-1" x-data>
                    <label class="flex flex-1 items-center gap-2 py-3">
                        <input class="pkg-check" type="checkbox" name="favorites[]" value="{{ $key }}" @checked(in_array($key, $favoriteConfig['selected_keys'], true))>
                        {{ $choices[$key]['label'] }}
                    </label>
                    <button type="button" x-cloak class="p-3" aria-label="Naikkan {{ $choices[$key]['label'] }}" @click="$el.parentElement.previousElementSibling?.before($el.parentElement); $el.focus()">↑</button>
                    <button type="button" x-cloak class="p-3" aria-label="Turunkan {{ $choices[$key]['label'] }}" @click="$el.parentElement.nextElementSibling?.after($el.parentElement); $el.focus()">↓</button>
                </li>
            @endforeach
        </ul>
        <button type="submit" class="btn-primary">Simpan Favorit</button>
        <button type="submit" name="reset" value="1" class="btn-secondary">Kembalikan ke Favorit Awal</button>
    </form>
</details>
