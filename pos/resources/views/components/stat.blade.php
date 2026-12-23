{{-- One figure with its label; the slot is the small line under it. "hero" is the filled primary card. --}}
@props(['label', 'value', 'hero' => false])

{{-- --chars is the longest word: a figure too long for its card gets smaller instead of breaking (components.css). --}}
<dl {{ $attributes->class(['tk-stat', 'tk-stat--hero' => $hero])->style('--chars: '.max(array_map(mb_strlen(...), explode(' ', $value)))) }}>
    <dt class="tk-stat__label">{{ $label }}</dt>
    <dd class="tk-stat__value">{{ $value }}</dd>
    @if ($slot->isNotEmpty())
        <dd class="tk-stat__delta">{{ $slot }}</dd>
    @endif
</dl>
