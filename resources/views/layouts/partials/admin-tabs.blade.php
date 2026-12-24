@php
    $mainTab = $tabs[0];
    $compact = count($tabs) > 4;
@endphp
<nav class="pkg-panel mb-4 p-2 text-sm" aria-label="Menu terkait">
    <div class="flex flex-wrap items-center gap-2">
        @foreach($tabs as $tab)
            @continue($compact && !$loop->first && !$tab['active'])
            <a class="{{ $tab['active'] ? 'btn-primary' : 'btn-secondary' }}" href="{{ $tab['url'] }}"
               @if($tab['active']) aria-current="page" @endif
               @if(!empty($tab['target'])) target="{{ $tab['target'] }}" rel="noopener" @endif>
                {{ $tab['label'] }} @if($tab['badge'])<strong>{{ $tab['badge'] }}</strong>@endif
            </a>
        @endforeach
    </div>
    @if($compact)
        <details class="desk-group">
            <summary class="cursor-pointer px-3 py-3 font-bold">Fitur lainnya · {{ $mainTab['label'] }}</summary>
            <div class="desk-columns">
                @foreach($tabs as $tab)
                    @continue($loop->first || $tab['active'])
                    <a class="desk-link px-3" href="{{ $tab['url'] }}" @if(!empty($tab['target'])) target="{{ $tab['target'] }}" rel="noopener" @endif>
                        {{ $tab['label'] }} @if($tab['badge'])<strong>{{ $tab['badge'] }}</strong>@endif
                    </a>
                @endforeach
            </div>
        </details>
    @endif
</nav>
