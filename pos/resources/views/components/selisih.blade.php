{{-- A cash or QRIS difference in words with an icon (DESIGN.md: never a bare minus, never colour alone). Null: not entered yet. --}}
@props(['amount'])

@if ($amount === null)
    <span {{ $attributes->class('inline-flex items-center gap-1 rounded-sm bg-surface-muted px-1 py-0.5 text-body-sm text-fg') }}>
        <x-icon.info class="size-4 shrink-0" />{{ __('Not entered yet') }}
    </span>
@elseif ($amount === 0)
    <span {{ $attributes->class('inline-flex items-center gap-1 rounded-sm bg-success-subtle px-1 py-0.5 text-body-sm text-success') }}>
        <x-icon.circle-check class="size-4 shrink-0" />{{ __('Balanced') }}
    </span>
@else
    <span {{ $attributes->class('inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-1 py-0.5 text-body-sm text-warning tabular-nums') }}>
        <x-icon.triangle-alert class="size-4 shrink-0" />{{ $amount < 0 ? __('Short :amount', ['amount' => rupiah(-$amount)]) : __('Over :amount', ['amount' => rupiah($amount)]) }}
    </span>
@endif
