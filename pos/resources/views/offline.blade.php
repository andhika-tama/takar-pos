{{-- OFF-1, OFF-7: what the service worker shows for a page opened offline, and for a till never opened on this device. --}}
<x-layouts::guest :title="__('No connection')" class="justify-center gap-5 pt-6">
    <div class="tk-empty p-0" role="alert">
        <span class="tk-empty__icon size-20 bg-warning-subtle text-warning"><x-icon.wifi-off class="size-9" /></span>
        <h1 class="mt-1.5 text-[24px] font-extrabold">{{ __('No connection') }}</h1>
        <p class="text-fg-muted">{{ __('This page needs the internet. The till still works without the internet.') }}</p>
    </div>

    <a href="{{ route('pos') }}" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block"><x-icon.shopping-cart class="ic-sm" />{{ __('Start selling') }}</a>
    <button type="button" onclick="location.reload()" class="tk-btn tk-btn--secondary tk-btn--block"><x-icon.refresh-cw class="ic-sm" />{{ __('Try again') }}</button>

    <div class="tk-banner tk-banner--neutral mt-3">
        <x-icon.triangle-alert class="ic-sm" />
        <span>{{ __('Has the till never opened on this phone? Connect to the internet once and open the till. After that the till works without the internet.') }}</span>
    </div>
</x-layouts::guest>
