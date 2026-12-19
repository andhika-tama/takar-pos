{{-- REV-1: where an offline sale came from, its two times and why it is flagged. Nothing for an online sale. --}}
@if ($sale->device_id)
    <p class="flex w-full flex-wrap items-center gap-x-2 text-body-sm text-fg-muted tabular-nums">
        <span class="{{ $deviceClass ?? '' }}">{{ $sale->device->label }}</span>
        @if (! $sale->clock_flagged)
            <span>{{ __('Device time') }}: {{ waktu($sale->sold_at, $timeZone) }}</span>
        @endif
        <span>{{ __('Received') }}: {{ waktu($sale->received_at, $timeZone) }}</span>
    </p>
    @if ($sale->clock_flagged)
        <span class="inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-body-sm text-warning">
            <x-icon.clock class="size-4" />{{ __('Device clock wrong') }}
        </span>
    @endif
    @if ($sale->cashier_flagged)
        <span class="inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-body-sm text-warning">
            <x-icon.triangle-alert class="size-4" />{{ __('Kasir was inactive when this synced') }}
        </span>
    @endif
@endif
