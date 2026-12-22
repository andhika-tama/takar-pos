{{-- Stok opname: a counted line against the stock recorded when it was counted. Needs $difference. --}}
@if ($difference === 0)
    <span class="tk-badge tk-badge--success"><x-icon.check class="ic-xs" />{{ __('Balanced') }}</span>
@else
    <span class="tk-badge tk-badge--warning">{{ __('Difference :count', ['count' => ($difference > 0 ? '+' : '−').angka(abs($difference))]) }}</span>
@endif
