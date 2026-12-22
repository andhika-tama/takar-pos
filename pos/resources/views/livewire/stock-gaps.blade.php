<div class="flex flex-col gap-6">
    <x-page-head :title="__('Stock')" />

    <p class="text-body text-fg-muted">{{ __('An offline sale sold more than was on hand. Stock stopped at zero. Count the shelf and enter the real stock to close the gap.') }}</p>

    @if ($open->isEmpty())
        <p class="flex items-start gap-2 rounded-md bg-surface-muted p-3 text-body text-fg">
            <x-icon.circle-check class="mt-0.5 size-5 shrink-0" />{{ __('No open stock gaps.') }}
        </p>
    @else
        <ul class="flex flex-col gap-3">
            @foreach ($open as $gap)
                @php($unit = $gap->product->units->first()->name)
                <li wire:key="gap-{{ $gap->id }}" class="flex flex-col gap-3 rounded-lg bg-surface p-4">
                    <div class="flex flex-col gap-1">
                        <p class="text-label">{{ $gap->product->name }}</p>
                        <p class="flex items-start gap-1 text-body text-warning tabular-nums">
                            <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />{{ __('Short by :count :unit', ['count' => angka($gap->quantity_short), 'unit' => $unit]) }}
                        </p>
                        <p class="text-body-sm text-fg-muted tabular-nums">
                            <a href="{{ route('sales.show', $gap->sale_id) }}" class="inline-flex min-h-11 items-center text-primary underline underline-offset-4">{{ $gap->sale->number }}</a>
                            · {{ $gap->device->label }} · {{ waktu($gap->created_at, $timeZone) }}
                        </p>
                        <p class="text-body-sm text-fg-muted tabular-nums">{{ __('On hand now: :count :unit', ['count' => angka($gap->product->stock_on_hand), 'unit' => $unit]) }}</p>
                    </div>

                    <form wire:submit="close({{ $gap->id }})" class="flex flex-col gap-3 border-t border-line pt-3">
                        <x-field :name="'counted.'.$gap->id" :label="__('Counted stock, in :unit', ['unit' => $unit])" wire:model="counted.{{ $gap->id }}" inputmode="numeric" autocomplete="off" />
                        <x-field :name="'reasons.'.$gap->id" :label="__('Reason')" wire:model="reasons.{{ $gap->id }}" autocomplete="off" />
                        <button type="submit" class="h-12 self-start rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong">{{ __('Close gap') }}</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($closed->isNotEmpty())
        <section class="flex flex-col gap-3">
            <h2 class="text-title">{{ __('Closed gaps') }}</h2>
            <ul class="divide-y divide-line bg-surface">
                @foreach ($closed as $gap)
                    <li wire:key="closed-{{ $gap->id }}" class="flex flex-col gap-1 px-4 py-3">
                        <p class="text-label">{{ $gap->product->name }}</p>
                        <p class="text-body tabular-nums">{{ __('Short by :count :unit', ['count' => angka($gap->quantity_short), 'unit' => $gap->product->units->first()->name]) }} · {{ __('Counted: :count', ['count' => angka($gap->counted_stock)]) }}</p>
                        <p class="text-body-sm text-fg-muted tabular-nums">
                            <a href="{{ route('sales.show', $gap->sale_id) }}" class="inline-flex min-h-11 items-center text-primary underline underline-offset-4">{{ $gap->sale->number }}</a>
                            · {{ $gap->device->label }}
                        </p>
                        <p class="text-body-sm text-fg-muted tabular-nums">{{ __('Closed by :name, :time.', ['name' => $gap->closedBy->name, 'time' => waktu($gap->closed_at, $timeZone)]) }}</p>
                    </li>
                @endforeach
            </ul>
            {{ $closed->links('partials.pagination') }}
        </section>
    @endif
</div>
