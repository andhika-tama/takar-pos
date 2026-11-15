{{-- STK-5: at or below the product's threshold. Warning colours, with an icon and a word. --}}
@props(['product'])

@if ($product->stock_on_hand <= $product->low_stock_threshold)
    <span {{ $attributes->class('inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-body-sm text-warning') }}>
        <x-icon.triangle-alert class="size-4" />{{ __('Low stock') }}
    </span>
@endif
