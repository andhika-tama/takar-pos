{{-- STK-5: at or below the product's threshold. Warning colours, danger when nothing is left, with an icon and a word. --}}
@props(['product'])

@if ($product->stock_on_hand <= $product->low_stock_threshold)
    <span {{ $attributes->class(['tk-badge', $product->stock_on_hand > 0 ? 'tk-badge--warning' : 'tk-badge--danger']) }}>
        <x-icon.triangle-alert class="ic-xs" />{{ $product->stock_on_hand > 0 ? __('Low stock') : __('Out of stock') }}
    </span>
@endif
