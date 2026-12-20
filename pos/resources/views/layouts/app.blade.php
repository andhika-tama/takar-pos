{{-- Owner shell: app bar and bottom navigation on phones, a 240 px sidebar from 1024 px. --}}
@props(['title'])

<!doctype html>
<html lang="id">
<head>
    @include('partials.head')
</head>
<body class="bg-canvas font-sans text-body text-fg antialiased">
<div class="flex h-dvh flex-col lg:flex-row">
    <aside class="hidden w-60 shrink-0 flex-col border-r border-line bg-surface lg:flex">
        <p class="flex h-16 shrink-0 items-center px-6 text-title font-extrabold text-primary">{{ config('app.name') }}</p>

        <nav aria-label="{{ __('Main menu') }}" class="flex min-h-0 flex-1 flex-col overflow-y-auto">
            <x-nav-link :href="route('home')" :active="request()->routeIs('home')" class="flex h-12 items-center gap-3 px-6">
                <x-icon.house class="size-6" />{{ __('Home') }}
            </x-nav-link>
            <x-nav-link :href="route('pos')" :active="false" class="flex h-12 items-center gap-3 px-6">
                <x-icon.shopping-cart class="size-6" />{{ __('Sell') }}
            </x-nav-link>

            @include('partials.nav-groups')
        </nav>

        <form method="POST" action="{{ route('logout') }}" data-unsent-guard="{{ __('Cannot sign out: :count sales not sent yet.') }}" class="border-t border-line">
            @csrf
            <button type="submit" class="flex h-12 w-full items-center gap-3 px-6 text-body-sm text-fg-muted">
                <x-icon.log-out class="size-6" />{{ __('Sign out') }}
            </button>
            <x-unsent-refusal class="px-6 pb-3" />
        </form>
    </aside>

    <div class="flex min-h-0 flex-1 flex-col">
        <header class="flex h-14 shrink-0 items-center border-b border-line bg-surface px-4 lg:h-16 lg:px-6">
            <h1 class="text-title lg:text-headline">{{ $title }}</h1>
        </header>

        <main class="min-h-0 flex-1 overflow-y-auto p-4 lg:p-6">
            <div class="mx-auto max-w-180 lg:max-w-300">
                @if (config('takar.demo'))
                    {{-- DEMO-2: every Owner page says the figures are made up. --}}
                    <p class="mb-4 flex items-start gap-2 rounded-md bg-surface-muted p-3 text-body text-fg">
                        <x-icon.info class="mt-0.5 size-5 shrink-0" />{{ __('Sample data (synthetic)') }}
                    </p>
                @endif
                {{ $slot }}
            </div>
        </main>

        {{-- Phones: Beranda, Jual, Stok, Restock and Lainnya; Lainnya opens every other page, grouped, in a bottom sheet (no JS: popover). --}}
        <nav aria-label="{{ __('Main menu') }}" class="shrink-0 border-t border-line bg-surface pb-safe shadow-sheet lg:hidden">
            <div class="grid h-16 grid-cols-5">
                <x-nav-link :href="route('home')" :active="request()->routeIs('home')" class="flex flex-col items-center justify-center gap-1">
                    <x-icon.house class="size-6" />{{ __('Home') }}
                </x-nav-link>
                <x-nav-link :href="route('pos')" :active="false" class="flex flex-col items-center justify-center gap-1">
                    <x-icon.shopping-cart class="size-6" />{{ __('Sell') }}
                </x-nav-link>
                <x-nav-link :href="route('products')" :active="request()->routeIs('products')" class="flex flex-col items-center justify-center gap-1">
                    <x-icon.package class="size-6" />{{ __('Stock') }}
                </x-nav-link>
                <x-nav-link :href="route('restock')" :active="request()->routeIs('restock', 'restock.orders')" class="flex flex-col items-center justify-center gap-1">
                    <x-icon.truck class="size-6" />{{ __('Restock') }}
                </x-nav-link>
                @php($moreActive = request()->routeIs('categories', 'settings', 'staff', 'suppliers', 'stock.*', 'closing', 'reports.*', 'data'))
                <button type="button" popovertarget="more-menu"
                    class="flex flex-col items-center justify-center gap-1 text-body-sm {{ $moreActive ? 'bg-primary-subtle text-primary-strong' : 'text-fg-muted' }}">
                    <x-icon.menu class="size-6" />{{ __('More') }}
                </button>
            </div>
        </nav>

        <div id="more-menu" popover aria-labelledby="more-menu-title"
            class="inset-x-0 top-auto bottom-0 m-0 h-auto max-h-sheet w-full max-w-full overflow-y-auto rounded-t-lg border-0 bg-surface p-0 pb-safe text-fg shadow-sheet backdrop:bg-scrim lg:hidden">
            <div class="flex items-center justify-between gap-2 px-4 pt-4">
                <h2 id="more-menu-title" class="text-title">{{ __('More') }}</h2>
                <button type="button" popovertarget="more-menu" popovertargetaction="hide" aria-label="{{ __('Close') }}" class="grid size-11 place-items-center rounded-md">
                    <x-icon.x class="size-6" />
                </button>
            </div>
            <nav aria-label="{{ __('More') }}">
                @include('partials.nav-groups')
            </nav>
            <form method="POST" action="{{ route('logout') }}" data-unsent-guard="{{ __('Cannot sign out: :count sales not sent yet.') }}" class="mt-4 border-t border-line">
                @csrf
                <button type="submit" class="flex h-12 w-full items-center gap-3 px-6 text-body-sm text-fg-muted">
                    <x-icon.log-out class="size-6" />{{ __('Sign out') }}
                </button>
                <x-unsent-refusal class="px-6 pb-3" />
            </form>
        </div>
    </div>
</div>
</body>
</html>
