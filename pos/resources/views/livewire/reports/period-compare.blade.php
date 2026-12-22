{{-- This week and this month against the same days before. On Beranda until Laporan takes it (T4.13). --}}
<section aria-labelledby="kpi-title" class="flex flex-col gap-3">
    <div>
        <h2 id="kpi-title" class="text-title">{{ __('Omzet') }}</h2>
        <p class="text-body-sm text-fg-muted">{{ __('Figures are net of voids and returns and exclude tax.') }}</p>
    </div>
    <dl class="grid gap-3 lg:grid-cols-2">
        @foreach (array_slice($kpis, 1, 2) as $kpi)
            <div wire:key="kpi-{{ $loop->index }}" class="rounded-lg bg-surface p-4">
                <dt class="text-body-sm text-fg-muted">{{ $kpi['label'] }}</dt>
                <dd class="text-money-lg tabular-nums">{{ rupiah($kpi['amount']) }}</dd>
                {{-- The comparison is never green or red (DESIGN.md KPI tile). --}}
                <dd class="flex items-center gap-1 text-body-sm text-fg tabular-nums">
                    @if ($kpi['trend'] === 'up')
                        <x-icon.trending-up class="size-4 shrink-0" /><span class="sr-only">{{ __('Up') }}</span>
                    @elseif ($kpi['trend'] === 'down')
                        <x-icon.trending-down class="size-4 shrink-0" /><span class="sr-only">{{ __('Down') }}</span>
                    @endif
                    {{ $kpi['comparison'] }}
                </dd>
            </div>
        @endforeach
    </dl>
</section>
