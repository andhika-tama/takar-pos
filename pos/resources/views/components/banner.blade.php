{{-- A notice with the icon of its tone (neutral, success, warning, danger). Only danger interrupts a screen reader. --}}
@props(['tone' => 'neutral'])

@php
    [$class, $icon] = match ($tone) {
        'neutral' => ['tk-banner--neutral', 'info'],
        'success' => ['tk-banner--success', 'circle-check'],
        'warning' => ['tk-banner--warning', 'triangle-alert'],
        'danger' => ['tk-banner--danger', 'circle-x'],
    };
@endphp

<div {{ $attributes->class(['tk-banner', $class]) }} @if ($tone === 'danger') role="alert" @endif>
    <x-dynamic-component :component="'icon.'.$icon" class="ic-sm" />
    <div class="min-w-0 flex-1">{{ $slot }}</div>
</div>
