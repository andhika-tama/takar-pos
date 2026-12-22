{{-- Nothing to show: an icon, what is missing, then the slot for the explanation and a button. --}}
@props(['icon', 'title'])

<div {{ $attributes->class('tk-empty') }}>
    <span class="tk-empty__icon"><x-dynamic-component :component="'icon.'.$icon" class="ic" /></span>
    <p class="text-label-lg">{{ $title }}</p>
    {{ $slot }}
</div>
