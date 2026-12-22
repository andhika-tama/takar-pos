@php
    $soldOn = $sale->sold_at->copy()->setTimezone($timeZone)->translatedFormat('l, j M Y · H.i');
    $state = $voided ? 'voided' : ($corrections->isNotEmpty() ? 'returns' : null);
    $unit = fn ($item) => $item->unit_factor > 1 ? "{$item->unit_name} ({$item->unit_factor})" : $item->unit_name;
    $corrected = fn ($correction) => $correction->items->map(fn ($row) => angka($row->quantity).' '.($row->saleItem->unit_factor > 1 ? $row->saleItem->unit_name.' ' : '').$row->saleItem->product_name)->implode(', ');
    $left = fn ($item) => $item->quantity - (int) ($returned[$item->id] ?? 0);
    $correctable = ! $voided && $items->contains(fn ($item) => $left($item) > 0);
@endphp
<div class="flex flex-col gap-4 lg:gap-6">
    <x-page-head :title="__('Sale :number', ['number' => $sale->number])" :sub="$soldOn" :back="route('sales.index')" :back-label="__('History')">
        <x-slot:badge>
            @if ($state)
                <span class="ml-2 align-middle max-lg:hidden">@include('livewire.sales.state-badge')</span>
            @endif
        </x-slot:badge>
    </x-page-head>

    {{-- The phone's header has room for the title only. --}}
    <p class="flex flex-wrap items-center justify-between gap-2 text-body-sm text-fg-muted lg:hidden">
        <span>{{ $soldOn }}</span>
        @if ($state)
            @include('livewire.sales.state-badge')
        @endif
    </p>

    <div class="flex flex-col gap-4 lg:grid lg:grid-cols-2 lg:items-start">
        <div class="flex flex-col gap-4">
            <section class="tk-card overflow-hidden">
                <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Items') }}</h2></div>
                <table class="tk-table max-lg:block">
                    <thead class="sr-only lg:not-sr-only">
                        <tr>
                            <th scope="col">{{ __('Product') }}</th>
                            <th scope="col">{{ __('Quantity') }}</th>
                            <th scope="col" class="r">{{ __('Price') }}</th>
                            <th scope="col" class="r">{{ __('Subtotal') }}</th>
                        </tr>
                    </thead>
                    <tbody class="max-lg:block">
                        @foreach ($items as $item)
                            <tr wire:key="item-{{ $item->id }}" class="flex flex-wrap gap-x-2 border-line px-4 py-3 max-lg:border-t lg:table-row lg:p-0">
                                <td class="max-lg:w-full max-lg:border-0 max-lg:p-0">
                                    <span class="block font-semibold">{{ $item->product_name }}</span>
                                    @if ($item->item_discount > 0)
                                        <span class="block text-body-sm text-fg-muted">{{ __('Discount') }} −{{ rupiah($item->item_discount) }}</span>
                                    @endif
                                    @if ($item->promo_name)
                                        <span class="block text-body-sm text-fg-muted">{{ __('Promo') }}: {{ $item->promo_name }}</span>
                                    @endif
                                    @if ($returned[$item->id] ?? 0)
                                        <span class="block text-body-sm font-semibold text-warning">{{ __(':count returned', ['count' => angka((int) $returned[$item->id])]) }}</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap max-lg:border-0 max-lg:p-0">{{ angka($item->quantity) }} {{ $unit($item) }}</td>
                                <td class="r text-fg-muted max-lg:border-0 max-lg:p-0"><span class="lg:hidden">× </span>{{ angka($item->unit_price) }}</td>
                                <td class="r font-bold max-lg:ml-auto max-lg:border-0 max-lg:p-0">{{ angka($item->unit_price * $item->quantity) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="border-t border-line px-4 py-4 lg:px-5">
                    <div class="tk-totals">
                        <div class="tk-totals__row"><span>{{ __('Subtotal') }}</span><span>{{ rupiah($sale->gross_total) }}</span></div>
                        @if ($sale->item_discount_total > 0)
                            <div class="tk-totals__row"><span>{{ __('Item discounts') }}</span><span>−{{ rupiah($sale->item_discount_total) }}</span></div>
                        @endif
                        @if ($sale->transaction_discount_amount > 0)
                            <div class="tk-totals__row"><span>{{ __('Transaction discount') }}</span><span>−{{ rupiah($sale->transaction_discount_amount) }}</span></div>
                        @endif
                        @if ($sale->tax_amount > 0)
                            <div class="tk-totals__row"><span>{{ __('Tax') }}</span><span>{{ rupiah($sale->tax_amount) }}</span></div>
                        @endif
                        @foreach ($corrections as $correction)
                            <div class="tk-totals__row gap-3" wire:key="total-{{ $correction->id }}">
                                <span>{{ $correction->type === 'void' ? __('Void') : __('Return').' ('.$correction->items->pluck('saleItem.product_name')->implode(', ').')' }}</span>
                                <span class="whitespace-nowrap">−{{ rupiah($correction->refund_total) }}</span>
                            </div>
                        @endforeach
                        <div class="tk-totals__grand"><span>{{ $corrections->isEmpty() ? __('Total') : __('Total now') }}</span><b>{{ rupiah($sale->grand_total - $refunded) }}</b></div>
                    </div>
                </div>
            </section>

            @if ($corrections->isNotEmpty())
                <section class="tk-card">
                    <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Correction history') }}</h2></div>
                    <ul class="flex flex-col gap-4 px-5 pt-1 pb-5">
                        @foreach ($corrections as $correction)
                            <li wire:key="correction-{{ $correction->id }}" class="flex gap-3">
                                <span class="tk-attn__icon {{ $correction->type === 'void' ? 'tk-attn__icon--danger' : 'tk-attn__icon--warning' }}">
                                    @if ($correction->type === 'void')
                                        <x-icon.circle-x class="ic-sm" />
                                    @else
                                        <x-icon.undo-2 class="ic-sm" />
                                    @endif
                                </span>
                                <div class="min-w-0">
                                    <b class="block">{{ $correction->type === 'void' ? __('Void') : __('Return') }} {{ $corrected($correction) }}</b>
                                    <span class="text-body-sm text-fg-muted">{{ $correction->owner->name }} · {{ waktu($correction->created_at, $timeZone) }} · “{{ $correction->reason }}”</span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>

        <div class="flex flex-col gap-4">
            <section class="tk-card">
                <div class="tk-card__head">
                    <h2 class="tk-card__title">{{ __('Payment') }}</h2>
                    <a href="{{ route('sales.receipt', $sale) }}" class="tk-btn tk-btn--ghost"><x-icon.receipt class="ic-sm" />{{ __('Receipt') }}</a>
                </div>
                <div class="flex flex-col gap-4 px-5 pt-1 pb-5">
                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-[15px] [&_dd]:text-right">
                        <dt class="text-fg-muted">{{ __('Payment method') }}</dt><dd class="font-semibold">{{ $payment->method === 'qris' ? __('QRIS') : __('Cash') }}</dd>
                        @if ($payment->method === 'tunai')
                            <dt class="text-fg-muted">{{ __('Paid') }}</dt><dd>{{ rupiah($payment->amount_tendered) }}</dd>
                            <dt class="text-fg-muted">{{ __('Change given') }}</dt><dd>{{ rupiah($payment->change_amount) }}</dd>
                        @endif
                        @if ($refunded > 0)
                            <dt class="text-fg-muted">{{ __('Refund money') }}</dt><dd>{{ __(':amount in cash', ['amount' => rupiah($refunded)]) }}</dd>
                        @endif
                        <dt class="text-fg-muted">{{ __('Cashier') }}</dt><dd>{{ $cashier->name }}@if ($sale->device_id) · {{ $sale->device->label }}@endif</dd>
                    </dl>
                    @if ($sale->device_id)
                        {{-- REV-1: when it was sold on the device and when the server got it. --}}
                        <div class="flex flex-col items-start gap-2 border-t border-line pt-3">
                            @include('livewire.sales.offline-marks', ['sale' => $sale, 'deviceClass' => 'hidden'])
                        </div>
                    @endif
                </div>
            </section>

            @if (! $voided)
                <section class="tk-card">
                    <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Sale correction') }}</h2></div>
                    <div class="flex flex-col gap-4 px-5 pb-5">
                        @if ($correctable)
                            <form wire:submit="returnItems" class="flex flex-col gap-4">
                                <p class="-mt-1.5 text-body-sm text-fg-muted">{{ __('Fill in how many are coming back. The items go back to stock and the money is refunded in cash.') }}</p>

                                <ul>
                                    @foreach ($items as $item)
                                        @if ($left($item) > 0)
                                            <li wire:key="return-{{ $item->id }}" class="flex items-center justify-between gap-3 border-t border-line py-2.5">
                                                <span class="min-w-0 text-[15px]">
                                                    <b class="block font-semibold">{{ $item->product_name }}</b>
                                                    <span class="text-body-sm text-fg-muted">{{ __('at most :count', ['count' => angka($left($item))]) }}</span>
                                                </span>
                                                <div class="tk-stepper shrink-0">
                                                    <button type="button" aria-label="{{ __('Decrease :name', ['name' => $item->product_name]) }}"
                                                        @click="$wire.quantities[{{ $item->id }}] = String(Math.max(0, (Number($wire.quantities[{{ $item->id }}]) || 0) - 1))">
                                                        <x-icon.minus class="ic-sm" />
                                                    </button>
                                                    <output x-text="$wire.quantities[{{ $item->id }}] || 0">0</output>
                                                    <button type="button" data-max="{{ $left($item) }}" aria-label="{{ __('Increase :name', ['name' => $item->product_name]) }}"
                                                        @click="$wire.quantities[{{ $item->id }}] = String(Math.min(Number($el.dataset.max), (Number($wire.quantities[{{ $item->id }}]) || 0) + 1))">
                                                        <x-icon.plus class="ic-sm" />
                                                    </button>
                                                </div>
                                            </li>
                                        @endif
                                    @endforeach
                                </ul>
                                @error('items')
                                    <p role="alert" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                                @enderror

                                <x-field name="reason" :label="__('Reason')" :placeholder="__('e.g. damaged packaging')" wire:model="reason" autocomplete="off" />
                                @error('sale')
                                    <p role="alert" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                                @enderror

                                <button type="submit" class="tk-btn tk-btn--secondary tk-btn--block" :disabled="! Object.values($wire.quantities).some((q) => Number(q) > 0)">{{ __('Return items') }}</button>
                                @if ($corrections->isEmpty())
                                    <button type="button" wire:click="confirmVoid" class="tk-btn tk-btn--ghost tk-btn--block text-danger">{{ __('Void the whole sale') }}</button>
                                @endif
                            </form>
                        @endif
                        {{-- COR-2: a sale with a return cannot be voided. --}}
                        @if ($corrections->isNotEmpty())
                            <p class="text-center text-body-sm text-fg-muted">{{ __('The whole sale cannot be voided because it already has a return.') }}</p>
                        @endif
                    </div>
                </section>
            @endif
        </div>
    </div>

    @if ($confirmingReturn && $preview)
        <x-confirm-sheet :title="__('Return items from :number?', ['number' => $sale->number])" :confirm="__('Return items')" action="performReturn">
            <ul class="divide-y divide-line tabular-nums">
                @foreach ($preview['lines'] as $line)
                    <li wire:key="refund-{{ $line['item']->id }}" class="flex justify-between gap-3 py-2">
                        <span>{{ $line['item']->product_name }} × {{ angka($line['quantity']) }} {{ $line['item']->unit_name }}</span>
                        <span class="shrink-0">{{ rupiah($line['refund']) }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 flex justify-between text-title tabular-nums"><span>{{ __('Refund') }}</span><span>{{ rupiah($preview['total']) }}</span></p>
            <p class="mt-2 text-body-sm text-fg-muted">{{ __('Items go back to stock and the refund is paid in cash. This cannot be undone.') }}</p>
        </x-confirm-sheet>
    @endif

    @if ($confirmingVoid)
        <x-confirm-sheet :title="__('Void :number?', ['number' => $sale->number])" :confirm="__('Void sale')" action="void">
            {{ __('All items go back to stock and the full amount is refunded in cash. This cannot be undone.') }}
        </x-confirm-sheet>
    @endif
</div>
