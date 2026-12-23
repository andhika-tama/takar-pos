{{-- REDESIGN.md section 6: the page's one h1 with its actions and its destination's tabs; on phones a sticky 56 px header.
     Call it inside the Livewire root, so wire:click works in the actions slot. `back` marks a child page (no tabs);
     `backAction` names a wire method the back links call instead of loading `back`.
     A Kasir has no menu: the phone header at every width, with the way back to the till.
     `tabQuery` is added to every tab link, for a choice the tabs share. --}}
@props(['title', 'sub' => null, 'back' => null, 'backLabel' => null, 'backAction' => null, 'tab' => request()->query('tab'), 'actions' => null, 'badge' => null, 'tabQuery' => []])

@php
    $user = auth()->user();
    $menu = \App\Support\Menu::for($user);
    $owner = $menu !== [];
    // The page's own path, also during a Livewire update, whose request goes to Livewire's endpoint.
    $path = '/'.ltrim(\Livewire\Livewire::originalPath(), '/');
    $home = $owner && ! $back && $path === '/';
    $tabs = [];
    $current = null;
    foreach ($back ? [] : $menu as $destination) {
        foreach ($destination['tabs'] as $candidate) {
            if (route($candidate['route'], absolute: false) !== $path) {
                continue;
            }
            $tabs = $destination['tabs'];
            // A query tab wins over the plain tab of the same route.
            if (($candidate['query']['tab'] ?? null) === $tab || ($candidate['query'] === [] && $current === null)) {
                $current = $candidate;
            }
        }
    }
    $backUrl = $back ?? ($owner ? route('home') : route('pos'));
    $backLabel ??= $owner ? __('Back') : __('Back to selling');
@endphp

@if ($home)
    <header class="sticky top-0 z-20 -mx-4 flex h-14 items-center justify-between border-b border-line bg-surface px-4 lg:hidden">
        <span class="tk-logo">{{ Str::lower(config('app.name')) }}</span>
        <span class="tk-avatar">{{ $user->initials() }}</span>
    </header>
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-title lg:text-headline">{{ $title }}</h1>
            @if ($sub)
                <p class="mt-1 text-body-sm text-fg-muted">{{ $sub }}</p>
            @endif
        </div>
        @if ($actions)
            <div class="flex gap-2.5">{{ $actions }}</div>
        @endif
    </div>
@else
    <header class="sticky top-0 z-20 -mx-4 bg-surface {{ $tabs ? '' : 'border-b border-line' }} {{ $owner ? 'lg:static lg:mx-0 lg:flex lg:flex-col lg:gap-6 lg:border-0 lg:bg-transparent' : '' }}">
        <div class="flex h-14 items-center gap-1 px-2 {{ $owner ? 'lg:h-auto lg:flex-wrap lg:items-end lg:gap-4 lg:px-0' : '' }}">
            <a href="{{ $backUrl }}" @if ($backAction) wire:click.prevent="{{ $backAction }}" @endif aria-label="{{ $backLabel }}" class="tk-iconbtn tk-iconbtn--plain {{ $owner ? 'lg:hidden' : '' }}">
                <x-icon.chevron-left class="ic" />
            </a>
            <div class="min-w-0 flex-1">
                @if ($back && $owner)
                    <a href="{{ $back }}" @if ($backAction) wire:click.prevent="{{ $backAction }}" @endif class="tk-btn tk-btn--ghost mb-1.5 hidden h-11 px-0 lg:inline-flex"><x-icon.chevron-left class="ic-sm" />{{ $backLabel }}</a>
                @endif
                <h1 @if ($backAction) tabindex="-1" @endif class="truncate text-title {{ $owner ? 'lg:text-headline' : '' }}">{{ $title }}{{ $badge }}</h1>
                @if ($sub)
                    <p class="mt-1 hidden text-body-sm text-fg-muted lg:block">{{ $sub }}</p>
                @endif
            </div>
            @if ($actions)
                <div class="flex shrink-0 gap-2.5">{{ $actions }}</div>
            @endif
        </div>
        @if ($tabs)
            <nav class="tk-tabs px-4 lg:px-0" aria-label="{{ __('Sections') }}">
                @foreach ($tabs as $item)
                    <a class="tk-tab focus-visible:-outline-offset-3" href="{{ route($item['route'], $item['query'] + $tabQuery) }}" @if ($item === $current) aria-current="page" @endif>
                        {{ $item['label'] }}
                        @if ($item['count'])
                            <span class="tk-count bg-surface-muted text-fg">{{ angka($item['count']) }}</span>
                        @endif
                    </a>
                @endforeach
            </nav>
        @endif
    </header>
@endif

{{-- The side menu and the Lainnya sheet are outside the Livewire root, so an action does not redraw them: each new set of
     counts is copied into them. The key makes a changed set a new element, so it runs again. --}}
@if ($owner)
    @php($counts = json_encode(array_map(fn (array $destination) => $destination['count'] ? angka($destination['count']) : '', $menu)))
    <span hidden wire:key="menu-counts-{{ md5($counts) }}" data-counts="{{ $counts }}" x-data x-init="
        const counts = JSON.parse($el.dataset.counts);
        document.querySelectorAll('[data-menu-count]').forEach((el) => { el.textContent = counts[el.dataset.menuCount]; el.hidden = ! el.textContent; });
    "></span>
@endif

{{-- DEMO-2: every Owner page says the figures are made up. --}}
@if ($owner && config('takar.demo'))
    <p class="flex items-start gap-2 rounded-md bg-surface-muted p-3 text-body text-fg">
        <x-icon.info class="mt-0.5 size-5 shrink-0" />{{ __('Sample data (synthetic)') }}
    </p>
@endif

{{-- A form that closes or empties after a save says so here, without moving the page: the notice sticks below the phone
     header and its tabs (at the top of the scroller from 1024 px; a dialog stays above it). It leaves by itself; a promo's
     below-cost warning stays until the next action. The key makes each save a new notice, so it is read again. --}}
@php($stick = 'sticky z-10 lg:top-0 '.($tabs ? 'top-[calc(64px+var(--takar-control))]' : 'top-16'))
@if (session('notice'))
    <x-banner :tone="'success'" :class="$stick" role="status" wire:key="notice-{{ uniqid() }}" x-data="{ shown: true }" x-init="setTimeout(() => shown = false, 5000)" x-show="shown">{{ session('notice') }}</x-banner>
@endif
@if (session('belowCost'))
    <x-banner :tone="'warning'" :class="$stick.' max-h-[40dvh] overflow-y-auto'" role="status" tabindex="0">{{ session('belowCost') }}</x-banner>
@endif
