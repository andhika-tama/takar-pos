{{-- OFF-1, OFF-7: what the service worker shows for a page opened offline, and for a till never opened on this device. --}}
<x-layouts::guest :title="__('No connection')">
    <h1 class="text-headline font-extrabold text-primary">{{ config('app.name') }}</h1>

    <p role="alert" class="mt-4 flex gap-2 rounded-md bg-warning-subtle p-3 text-body text-warning">
        <x-icon.wifi-off class="size-5 shrink-0" />{{ __('No connection. This page needs the internet.') }}
    </p>
    <p class="mt-4 text-body text-fg-muted">{{ __('Has the till never opened on this device? Connect once first: open the till while online, and after that it works without the internet.') }}</p>

    <button type="button" onclick="location.reload()" class="mt-4 h-12 w-full rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong">{{ __('Try again') }}</button>
    <a href="{{ route('pos') }}" class="mt-2 flex h-12 items-center justify-center px-3 text-label text-primary underline-offset-4 hover:underline">{{ __('Open the till') }}</a>
</x-layouts::guest>
