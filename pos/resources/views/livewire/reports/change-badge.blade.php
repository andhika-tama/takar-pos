{{-- A card's change against the same day last week: colour, arrow and a spoken word. Nothing without a comparison. --}}
@if ($change !== null && $change !== 0)
    <span class="tk-badge {{ $change > 0 ? 'tk-badge--success' : 'tk-badge--danger' }}">
        <x-dynamic-component :component="'icon.'.($change > 0 ? 'trending-up' : 'trending-down')" class="ic-xs" />
        <span class="sr-only">{{ $change > 0 ? __('Up') : __('Down') }}</span>{{ abs($change) }}%
    </span>
@endif
