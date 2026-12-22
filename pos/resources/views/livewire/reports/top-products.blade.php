{{-- RPT-1: the ten best products of the chart window. On Beranda until Laporan takes it (T4.13). --}}
<section aria-labelledby="top-title" class="flex flex-col gap-3 rounded-lg bg-surface p-4">
    <div>
        <h2 id="top-title" class="text-title">{{ __('Top 10 products') }}</h2>
        <p class="text-body-sm text-fg-muted">{{ $window }}</p>
    </div>
    @forelse ($top as $row)
        <div wire:key="top-{{ $row['product_id'] }}" class="flex flex-col gap-1">
            <div class="flex items-baseline justify-between gap-3">
                <span class="text-label">{{ $row['name'] }}
                    @if (isset($lowMargin[$row['product_id']]))
                        <span class="ml-1 inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-body-sm text-warning"><x-icon.triangle-alert class="size-4" />{{ __('Low margin') }}</span>
                    @endif
                </span>
                <span class="text-money-sm tabular-nums">{{ rupiah($row['revenue']) }}</span>
            </div>
            <div class="h-2 bg-surface-muted" aria-hidden="true">
                <div class="h-2 bg-primary" style="width: {{ intdiv($row['revenue'] * 100, max(1, $top[0]['revenue'])) }}%"></div>
            </div>
            <span class="text-body-sm text-fg-muted tabular-nums">{{ __(':count sold (base units)', ['count' => angka($row['quantity'])]) }}</span>
        </div>
    @empty
        <p class="text-body text-fg-muted">{{ __('No sales in this period yet.') }}</p>
    @endforelse
</section>
