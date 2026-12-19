{{-- Restock rows (DESIGN.md "Restock row"): name and order quantity, the reason, then forecast, baseline, method and supplier. --}}
<ul class="divide-y divide-line bg-surface">
    @foreach ($rows as $row)
        <li wire:key="result-{{ $row['id'] }}" class="flex min-h-14 flex-col gap-1 p-4">
            <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
                <p class="flex flex-wrap items-center gap-2 text-label">
                    @if ($selectable ?? false)
                        <label class="-my-3 -ml-3 flex size-11 shrink-0 cursor-pointer items-center justify-center">
                            <input type="checkbox" wire:model.live="selected" value="{{ $row['productId'] }}" @disabled(! $row['hasSupplier'])
                                aria-label="{{ __('Select :name', ['name' => $row['name']]) }}" class="size-6 accent-primary disabled:opacity-40">
                        </label>
                    @endif
                    {{ $row['name'] }}
                    @if ($row['status'] === 'insufficient_data')
                        <span class="inline-flex items-center gap-1 rounded-sm bg-surface-muted px-2 py-0.5 text-body-sm text-fg"><x-icon.info class="size-4" />{{ __('Not enough data') }}</span>
                    @elseif ($row['status'] === 'missing_lead_time')
                        <span class="inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-body-sm text-warning"><x-icon.triangle-alert class="size-4" />{{ __('No lead time') }}</span>
                    @endif
                </p>
                @if ($row['quantity'])
                    <p class="ml-auto text-right text-money-md tabular-nums">{{ __('Order :quantity', ['quantity' => $row['quantity']]) }}</p>
                @endif
            </div>
            <p class="text-body">{{ $row['reason'] }}</p>
            @if (($selectable ?? false) && ! $row['hasSupplier'])
                <p class="text-body-sm text-warning">{{ __('No supplier yet') }}</p>
            @endif
            <p class="text-body-sm text-fg-muted tabular-nums">{{ implode(' · ', array_filter([$row['forecast'], $row['baseline'], $row['method'], $row['supplier']])) }}</p>
        </li>
    @endforeach
</ul>
