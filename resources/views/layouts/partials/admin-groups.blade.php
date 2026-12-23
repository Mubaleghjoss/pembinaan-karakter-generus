@foreach($groups as $group)
    @php
        $links = collect($group['items']);
        $badge = $links->max('badge');
        $favoriteGroup = $group['label'] === 'Favorit Admin';
    @endphp
    <details class="desk-group text-sm text-gray-700 dark:text-gray-200" @if($links->contains('active', true) || $favoriteGroup || $group['label'] === 'Meja kerja') open @endif>
        <summary class="cursor-pointer rounded-lg px-3 py-3 font-bold hover:bg-gray-100 dark:hover:bg-gray-700">
            <span>{{ $group['label'] }}</span>
            @if($badge)<span class="text-xs" aria-label="Ada pemberitahuan"> •</span>@endif
        </summary>
        @foreach($links as $entry)
            <a class="desk-link rounded-lg px-3 hover:bg-gray-100 dark:hover:bg-gray-700" href="{{ $entry['url'] }}"
               @if($entry['active']) aria-current="page" @endif
               @if(!empty($entry['target'])) target="{{ $entry['target'] }}" rel="noopener" @endif
               @click="mobileMenuOpen = false">
                @include('layouts.partials.portal-mobile-icon', ['icon' => $entry['icon'], 'iconClass' => 'h-5 w-5 shrink-0'])
                <span class="flex-1">{{ $entry['label'] }}</span>
                @if(!empty($entry['badge']))<strong>{{ $entry['badge'] }}</strong>@endif
            </a>
        @endforeach
        @if($favoriteGroup)
            @include('layouts.partials.operational-favorite-editor')
        @endif
    </details>
@endforeach
