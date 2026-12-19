<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <a href="{{ route('sales.index') }}" class="inline-flex h-11 items-center gap-1 text-label text-primary underline">
            <x-icon.arrow-left class="size-5" />{{ __('Sales') }}
        </a>
        <a href="{{ route('sales.receipt', $sale) }}" class="inline-flex h-11 items-center gap-1 text-label text-primary underline">
            <x-icon.printer class="size-5" />{{ __('Receipt') }}
        </a>
        @if ($voided)
            <span class="inline-flex items-center gap-1 rounded-sm bg-danger-subtle px-2 py-0.5 text-body-sm text-danger">
                <x-icon.circle-x class="size-4" />{{ __('Voided') }}
            </span>
        @elseif ($corrections->isNotEmpty())
            <span class="inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-body-sm text-warning">
                <x-icon.triangle-alert class="size-4" />{{ __('Has returns') }}
            </span>
        @endif
    </div>

    <dl class="grid grid-cols-2 gap-x-3 gap-y-2 rounded-lg bg-surface p-4">
        <div><dt class="text-body-sm text-fg-muted">{{ __('Number') }}</dt><dd class="text-label">{{ $sale->number }}</dd></div>
        <div><dt class="text-body-sm text-fg-muted">{{ __('When') }}</dt><dd class="text-body">{{ waktu($sale->sold_at, $timeZone) }}</dd></div>
        <div><dt class="text-body-sm text-fg-muted">{{ __('Cashier') }}</dt><dd class="text-body">{{ $cashier->name }}</dd></div>
        <div><dt class="text-body-sm text-fg-muted">{{ __('Payment') }}</dt><dd class="text-body">{{ $payment->method === 'qris' ? __('QRIS') : __('Cash') }}</dd></div>
        @if ($payment->method === 'tunai')
            <div><dt class="text-body-sm text-fg-muted">{{ __('Paid') }}</dt><dd class="text-body tabular-nums">{{ rupiah($payment->amount_tendered) }}</dd></div>
            <div><dt class="text-body-sm text-fg-muted">{{ __('Change') }}</dt><dd class="text-body tabular-nums">{{ rupiah($payment->change_amount) }}</dd></div>
        @endif
    </dl>
    @if ($sale->device_id)
        <div class="flex flex-col items-start gap-2 rounded-lg bg-surface p-4">
            @include('livewire.sales.offline-marks', ['sale' => $sale->loadMissing('device')])
        </div>
    @endif

    <h2 class="text-title">{{ __('Items') }}</h2>
    <ul class="divide-y divide-line bg-surface">
        @foreach ($items as $item)
            <li wire:key="item-{{ $item->id }}" class="flex min-h-14 items-start justify-between gap-3 px-4 py-2">
                <div>
                    <p class="text-label">{{ $item->product_name }}</p>
                    <p class="text-body-sm text-fg-muted tabular-nums">
                        {{ angka($item->quantity) }} {{ $item->unit_factor > 1 ? "{$item->unit_name} ({$item->unit_factor})" : $item->unit_name }} × {{ rupiah($item->unit_price) }}
                    </p>
                    @if ($item->item_discount > 0)
                        <p class="text-body-sm text-fg-muted tabular-nums">{{ __('Discount') }} −{{ rupiah($item->item_discount) }}</p>
                    @endif
                    @if ($item->promo_name)
                        <p class="text-body-sm text-fg-muted">{{ __('Promo') }}: {{ $item->promo_name }}</p>
                    @endif
                    @if ($returned[$item->id] ?? 0)
                        <p class="text-body-sm text-warning tabular-nums">{{ __('Returned: :count', ['count' => angka((int) $returned[$item->id])]) }}</p>
                    @endif
                </div>
                <p class="shrink-0 text-label tabular-nums">{{ rupiah($item->net_total + $item->tax_share) }}</p>
            </li>
        @endforeach
    </ul>

    <dl class="flex flex-col gap-1 rounded-lg bg-surface p-4 tabular-nums">
        <div class="flex justify-between"><dt class="text-body">{{ __('Subtotal') }}</dt><dd class="text-body">{{ rupiah($sale->gross_total) }}</dd></div>
        @if ($sale->item_discount_total > 0)
            <div class="flex justify-between"><dt class="text-body">{{ __('Item discounts') }}</dt><dd class="text-body">−{{ rupiah($sale->item_discount_total) }}</dd></div>
        @endif
        @if ($sale->transaction_discount_amount > 0)
            <div class="flex justify-between"><dt class="text-body">{{ __('Transaction discount') }}</dt><dd class="text-body">−{{ rupiah($sale->transaction_discount_amount) }}</dd></div>
        @endif
        @if ($sale->tax_amount > 0)
            <div class="flex justify-between"><dt class="text-body">{{ __('Tax') }}</dt><dd class="text-body">{{ rupiah($sale->tax_amount) }}</dd></div>
        @endif
        <div class="flex justify-between"><dt class="text-title">{{ __('Total') }}</dt><dd class="text-title">{{ rupiah($sale->grand_total) }}</dd></div>
    </dl>

    @if ($corrections->isNotEmpty())
        <h2 class="text-title">{{ __('Corrections') }}</h2>
        <ul class="divide-y divide-line bg-surface">
            @foreach ($corrections as $correction)
                <li wire:key="correction-{{ $correction->id }}" class="flex flex-col gap-1 px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <p class="text-label">{{ $correction->type === 'void' ? __('Void') : __('Return') }}</p>
                        <p class="text-label tabular-nums">{{ __('Refund') }} {{ rupiah($correction->refund_total) }}</p>
                    </div>
                    <p class="text-body-sm text-fg-muted">{{ waktu($correction->created_at, $timeZone) }} · {{ $correction->owner->name }}</p>
                    <p class="text-body">{{ $correction->reason }}</p>
                    <ul class="text-body-sm text-fg-muted tabular-nums">
                        @foreach ($correction->items as $row)
                            <li>{{ $row->saleItem->product_name }}: {{ angka($row->quantity) }} {{ $row->saleItem->unit_name }}</li>
                        @endforeach
                    </ul>
                </li>
            @endforeach
        </ul>
    @endif

    @if (! $voided && $items->contains(fn ($item) => $item->quantity > (int) ($returned[$item->id] ?? 0)))
        <form wire:submit="returnItems" class="flex flex-col gap-4 rounded-lg bg-surface p-4">
            <h2 class="text-title">{{ __('Correct this sale') }}</h2>
            <p class="text-body-sm text-fg-muted">{{ __('To return items, fill in how many of each. To void the whole sale, leave the numbers empty.') }}</p>

            @foreach ($items as $item)
                @php($left = $item->quantity - (int) ($returned[$item->id] ?? 0))
                @if ($left > 0)
                    <x-field :name="'quantities.'.$item->id" :label="__(':name, up to :count', ['name' => $item->product_name, 'count' => angka($left)])"
                        wire:model="quantities.{{ $item->id }}" inputmode="numeric" autocomplete="off" />
                @endif
            @endforeach
            @error('items')
                <p class="flex items-start gap-1 text-body-sm text-danger"><x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}</p>
            @enderror

            <x-field name="reason" :label="__('Reason')" wire:model="reason" autocomplete="off" />
            @error('sale')
                <p class="flex items-start gap-1 text-body-sm text-danger"><x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}</p>
            @enderror

            <div class="flex flex-col gap-2 sm:flex-row">
                <button type="submit" class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">{{ __('Return items') }}</button>
                @if ($corrections->isEmpty())
                    <button type="button" wire:click="confirmVoid" class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">
                        {{ __('Void sale') }}
                    </button>
                @endif
            </div>
        </form>
    @endif

    @if ($confirmingReturn && $preview)
        <x-confirm-sheet :title="__('Return items from :number?', ['number' => $sale->number])" :confirm="__('Return items')" action="performReturn">
            <ul class="divide-y divide-line tabular-nums">
                @foreach ($preview['lines'] as $line)
                    <li class="flex justify-between gap-3 py-2">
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
