{{-- A cash or QRIS difference in words with an icon (REDESIGN.md section 5: never a bare minus, never colour alone). Null: not entered yet. --}}
@props(['amount'])

@if ($amount === null)
    <span {{ $attributes->class('tk-badge tk-badge--neutral') }}>
        <x-icon.info class="ic-xs" />{{ __('Not entered yet') }}
    </span>
@elseif ($amount === 0)
    <span {{ $attributes->class('tk-badge tk-badge--success') }}>
        <x-icon.circle-check class="ic-xs" />{{ __('Balanced') }}
    </span>
@elseif ($amount < 0)
    <span {{ $attributes->class('tk-badge tk-badge--danger') }}>
        <x-icon.triangle-alert class="ic-xs" />{{ __('Short :amount', ['amount' => rupiah(-$amount)]) }}
    </span>
@else
    <span {{ $attributes->class('tk-badge tk-badge--warning') }}>
        <x-icon.triangle-alert class="ic-xs" />{{ __('Over :amount', ['amount' => rupiah($amount)]) }}
    </span>
@endif
