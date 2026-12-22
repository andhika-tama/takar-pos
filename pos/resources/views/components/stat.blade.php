{{-- One figure with its label; the slot is the small line under it. "hero" is the filled primary card. --}}
@props(['label', 'value', 'hero' => false])

<dl {{ $attributes->class(['tk-stat', 'tk-stat--hero' => $hero]) }}>
    <dt class="tk-stat__label">{{ $label }}</dt>
    <dd class="tk-stat__value">{{ $value }}</dd>
    @if ($slot->isNotEmpty())
        <dd class="tk-stat__delta">{{ $slot }}</dd>
    @endif
</dl>
