@php($iconKind = strtolower((string) ($kind ?? 'awaiting')))
<svg class="gta-status-svg" width="14" height="14" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
    @switch($iconKind)
        @case('completed')
            <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/>
            <path d="m8 12.5 2.7 2.7L16.2 9.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
            @break
        @case('warning')
            <path d="M12 3.5 21.5 20h-19L12 3.5Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
            <path d="M12 9.5v4.5M12 17.2h.01" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
            @break
        @case('locked')
            <rect x="5" y="11" width="14" height="10" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/>
            <path d="M8 11V7.5a4 4 0 0 1 8 0V11" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
            @break
        @case('vehicle')
            <g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8">
                <path d="M2 17v-5l4-7h12l4 7v5ZM3 11h18M5 17v2m14-2v2M6 14h2m8 0h2"/>
            </g>
            @break
        @case('practical')
            <path d="M20 9a6 6 0 0 1-7 3L5 20a2 2 0 1 1-3-3l8-8a6 6 0 0 1 7-7l-4 4 3 3 4-4q1 2 0 4Z" stroke="currentColor" fill="none" stroke-width="1.8" stroke-linejoin="round"/>
            @break
        @case('completion')
            <path d="M4 22V3h16v12H4" stroke="currentColor" fill="none" stroke-width="1.8"/>
            <path d="M4 3h8v6H4zm8 6h8v6h-8z" fill="currentColor"/>
            @break
        @default
            <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/>
            <path d="M12 7.5v4.8l3.2 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    @endswitch
</svg>
