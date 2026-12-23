{{-- REDESIGN.md section 6, LainnyaHP: every destination that is not in the bottom menu, in a bottom sheet. --}}
@php
    [$shop, $staff, $data] = $menu['settings']['tabs'];
    $running = \App\Models\Promo::inForce(now())->count();
    $kasirs = \App\Models\User::where('role', \App\Enums\Role::Kasir)->where('active', true)->count();
    $backup = \App\Support\Backup::lastSuccessfulAt();
    $row = fn (array $item, string $icon, ?string $sub = null, ?string $menu = null, ?string $title = null, ?int $count = null) => [
        'href' => route($item['route']), 'current' => request()->routeIs(...($item['routes'] ?? [$item['route']])), 'title' => $title ?? $item['label'], 'icon' => $icon, 'sub' => $sub, 'menu' => $menu, 'count' => $count,
    ];
    $groups = [
        '' => [
            $row($menu['sales'], 'receipt', Str::ucfirst(Str::lower(implode(', ', array_column($menu['sales']['tabs'], 'label')))), 'sales', count: $menu['sales']['count']),
            $row($menu['promos'], 'tag', $running ? __(':count running', ['count' => angka($running)]) : null),
            $row($menu['reports'], 'chart-column', __('Omzet, profit, tax')),
        ],
        __('Shop') => [
            $row($shop, 'store', title: __('Shop settings')),
            $row($staff, 'users', $kasirs ? __(':count active kasir', ['count' => angka($kasirs)]) : null),
            $row($data, 'download', $backup ? __('Last backup: :time', ['time' => waktu($backup, \App\Models\ShopSetting::current()->time_zone)]) : __('No backup yet.')),
        ],
    ];
@endphp

<div id="more-menu" popover role="dialog" aria-modal="true" aria-labelledby="more-menu-title" x-data="{ open: false }" @toggle="open = $event.newState === 'open'" x-trap.noreturn="open"
    class="tk-sheet inset-x-0 top-auto bottom-0 m-0 h-auto max-h-sheet w-full max-w-full overflow-y-auto border-0 pb-[calc(20px+var(--safe-bottom))] text-fg backdrop:bg-scrim lg:hidden">
    <div class="tk-sheet__handle"></div>
    <div class="mb-1 flex items-center justify-between gap-2">
        <h2 id="more-menu-title" class="tk-sheet__title">{{ __('More') }}</h2>
        <button type="button" popovertarget="more-menu" popovertargetaction="hide" aria-label="{{ __('Close') }}" class="tk-iconbtn tk-iconbtn--plain">
            <x-icon.x class="ic" />
        </button>
    </div>
    <nav aria-label="{{ __('More') }}">
        @foreach ($groups as $label => $rows)
            @if ($label !== '')
                <p class="px-1 pt-4 text-caption text-fg-muted uppercase">{{ $label }}</p>
            @endif
            <div>
                @foreach ($rows as $item)
                    <a href="{{ $item['href'] }}" @if ($item['current']) aria-current="page" @endif class="tk-row px-1 py-3.5">
                        <span class="tk-attn__icon tk-attn__icon--neutral"><x-dynamic-component :component="'icon.'.$item['icon']" class="ic-sm" /></span>
                        <span class="tk-row__text">
                            <span class="tk-row__title">{{ $item['title'] }}</span>
                            @if ($item['sub'])
                                <span class="tk-row__sub">{{ $item['sub'] }}</span>
                            @endif
                        </span>
                        @if ($item['menu'])
                            <span class="tk-count" data-menu-count="{{ $item['menu'] }}" @if (! $item['count']) hidden @endif>{{ angka($item['count'] ?? 0) }}</span>
                        @endif
                        <x-icon.chevron-right class="ic-sm text-fg-muted" />
                    </a>
                @endforeach
            </div>
        @endforeach
    </nav>
    <form method="POST" action="{{ route('logout') }}" data-unsent-guard="{{ $signOutRefused }}" class="mt-3">
        @csrf
        <button type="submit" class="tk-btn tk-btn--ghost tk-btn--block text-fg-muted">
            <x-icon.log-out class="ic-sm" />{{ __('Sign out') }}
        </button>
        <x-unsent-refusal class="px-1 pt-2" />
    </form>
</div>
