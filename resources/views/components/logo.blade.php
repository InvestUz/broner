@props(['wordmark' => true])

{{-- The Broner mark: a lowercase b on a brand tile. The same drawing is in public/brand/broner-mark.svg and the favicon. --}}
<span {{ $attributes->class('inline-flex items-center gap-2') }}>
    <svg viewBox="0 0 32 32" class="size-7 flex-none" aria-hidden="true">
        <rect width="32" height="32" rx="8" fill="var(--color-brand)"/>
        <rect x="8.6" y="6.5" width="3.6" height="19" rx="1.8" fill="var(--color-on-brand)"/>
        <circle cx="17" cy="18.7" r="5" fill="none" stroke="var(--color-on-brand)" stroke-width="3.6"/>
    </svg>
    @if ($wordmark)
        <span class="text-xl font-semibold tracking-tight max-[459px]:sr-only">Broner</span>
    @else
        <span class="sr-only">Broner</span>
    @endif
</span>
