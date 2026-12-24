@php
    $accordion = 'desk-'.\Illuminate\Support\Str::uuid();
@endphp
@foreach($groups as $group)
    @php
        $links = collect($group['items']);
        $account = $group['label'] === 'Akun';
        $single = $links->count() === 1 && !$account;
    @endphp
    @continue($links->isEmpty())
    @if($account)
        <div class="mt-3 border-t pt-2 text-sm" role="group" aria-label="Akun">
    @elseif(!$single)
        <details name="{{ $accordion }}" class="desk-group text-sm text-gray-700 dark:text-gray-200" @if($links->contains('active', true)) open @endif>
            <summary class="cursor-pointer rounded-lg px-3 py-3 font-bold hover:bg-gray-100 dark:hover:bg-gray-700">
                {{ $group['label'] }}
                @if($links->max('badge'))<span aria-label="Ada pemberitahuan"> •</span>@endif
            </summary>
    @endif
    @foreach($links as $entry)
        <a class="desk-link text-sm rounded-lg px-3 hover:bg-gray-100 dark:hover:bg-gray-700 {{ $single ? 'font-bold' : '' }}" href="{{ $entry['url'] }}"
           @if($entry['active']) aria-current="page" @endif
           @if(!empty($entry['target'])) target="{{ $entry['target'] }}" rel="noopener" @endif
           @click="mobileMenuOpen = false">
            @include('layouts.partials.portal-mobile-icon', ['icon' => $entry['icon'], 'iconClass' => 'h-5 w-5 shrink-0'])
            <span class="flex-1">{{ $single ? $group['label'] : $entry['label'] }}</span>
            @if(!empty($entry['badge']))<strong>{{ $entry['badge'] }}</strong>@endif
        </a>
    @endforeach
    @if($account)
        </div>
    @elseif(!$single)
        </details>
    @endif
@endforeach
