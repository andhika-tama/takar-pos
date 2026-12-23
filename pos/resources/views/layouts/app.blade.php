{{-- REDESIGN.md section 6: a side menu from 1024 px, a bottom menu and the Lainnya sheet below that. A Kasir (at /closing)
     gets neither. Each page brings its own title bar (x-page-head). --}}
@props(['title'])

@php
    $user = auth()->user();
    $menu = \App\Support\Menu::for($user);
    $at = fn (string $key) => request()->routeIs(...$menu[$key]['routes']);
    $signOutRefused = __('Cannot sign out: :count sales not sent yet.');
    \Livewire\Livewire::forceAssetInjection(); // Alpine for the Lainnya sheet, also on a page without a component (/data)
@endphp

<!doctype html>
<html lang="id">
<head>
    @include('partials.head')
</head>
<body class="bg-canvas font-sans text-body text-fg antialiased">
<div class="flex h-dvh flex-col lg:flex-row">
    @if ($menu)
        <nav aria-label="{{ __('Main menu') }}" class="tk-side hidden shrink-0 overflow-y-auto *:shrink-0 lg:flex">
            <div class="tk-side__brand"><span class="tk-logo">{{ Str::lower(config('app.name')) }}</span></div>
            <a href="{{ route('pos') }}" class="tk-btn tk-btn--primary tk-side__kasir justify-start">
                <x-icon.shopping-cart class="ic-sm" />{{ __('Start selling') }}
            </a>
            @foreach ($menu as $key => $destination)
                @if ($key === 'settings')
                    <div class="tk-side__label">{{ __('Shop') }}</div>
                @endif
                <x-nav-link :href="route($destination['route'])" :active="$at($key)">
                    <x-dynamic-component :component="'icon.'.$destination['icon']" class="ic-sm" />{{ $destination['label'] }}
                    <span class="tk-count" data-menu-count="{{ $key }}" @if (! $destination['count']) hidden @endif>{{ angka($destination['count'] ?? 0) }}</span>
                </x-nav-link>
            @endforeach
            <div class="tk-side__foot flex-wrap">
                <span class="tk-avatar">{{ $user->initials() }}</span>
                <span class="min-w-0 flex-1 text-body-sm font-semibold">
                    <span class="block truncate">{{ $user->name }}</span>
                    <span class="block font-medium text-fg-muted">{{ __('Owner') }}</span>
                </span>
                <form method="POST" action="{{ route('logout') }}" data-unsent-guard="{{ $signOutRefused }}" class="contents">
                    @csrf
                    <button type="submit" class="tk-iconbtn tk-iconbtn--plain" aria-label="{{ __('Sign out') }}">
                        <x-icon.log-out class="ic-sm" />
                    </button>
                    <x-unsent-refusal class="w-full" />
                </form>
            </div>
        </nav>
    @endif

    <div class="flex min-h-0 min-w-0 flex-1 flex-col">
        {{-- relative: absolute texts for screen readers stay in this scroller, or the whole page scrolls and takes the menu along. --}}
        {{-- scroll-p*: the room of the sticky header with its tabs and of the save bar, so the focus does not end up under them. --}}
        <main class="relative min-h-0 flex-1 scroll-pt-28 scroll-pb-44 overflow-y-auto px-4 pb-4 lg:scroll-p-0 {{ $menu ? 'lg:px-8 lg:pt-7 lg:pb-12' : '' }}">
            <div class="mx-auto {{ $menu ? 'max-w-180 lg:max-w-300' : 'max-w-100' }}">
                {{ $slot }}
            </div>
        </main>

        @if ($menu)
            <nav data-phone-nav aria-label="{{ __('Main menu') }}"
                class="tk-bnav relative z-20 h-[calc(var(--takar-bar)+var(--safe-bottom))] shrink-0 pb-[calc(6px+var(--safe-bottom))] lg:hidden">
                <x-nav-link :href="route('home')" :active="$at('home')">
                    <span class="pill"><x-icon.house class="ic-sm" /></span>{{ __('Home') }}
                </x-nav-link>
                <x-nav-link :href="route('products')" :active="$at('stock')">
                    <span class="pill"><x-icon.package class="ic-sm" /></span>{{ __('Stock') }}
                </x-nav-link>
                <x-nav-link :href="route('pos')" :active="false" class="kasir">
                    <span class="pill"><x-icon.shopping-cart class="size-[26px]" /></span>{{ __('Sell') }}
                </x-nav-link>
                <x-nav-link :href="route('restock')" :active="$at('restock')">
                    <span class="pill"><x-icon.truck class="ic-sm" /></span>{{ __('Restock') }}
                </x-nav-link>
                {{-- A button, so `.tk-bnav a` does not reach it. --}}
                @php($more = ! ($at('home') || $at('stock') || $at('restock')))
                <button type="button" popovertarget="more-menu" @if ($more) aria-current="true" @endif
                    class="flex cursor-pointer flex-col items-center gap-0.5 text-caption tracking-normal {{ $more ? 'font-bold text-primary-strong' : 'text-fg-muted' }}">
                    <span class="grid h-[30px] w-14 place-items-center rounded-full {{ $more ? 'bg-primary-subtle' : '' }}"><x-icon.ellipsis class="ic-sm" /></span>{{ __('More') }}
                </button>
            </nav>

            @include('partials.more-menu')
        @endif
    </div>
</div>
</body>
</html>
