<div class="flex flex-col gap-6">
    @if ($orders->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No draft orders. Tick products on the restock advice and press Create order.') }}</p>
        <a href="{{ route('restock') }}" class="inline-flex h-12 items-center self-start text-label text-primary underline underline-offset-4">{{ __('Restock advice') }}</a>
    @else
        {{-- One supplier per view (DESIGN.md): a segmented control picks it. --}}
        <div role="group" aria-label="{{ __('Supplier') }}" class="flex overflow-hidden rounded-md border border-line-strong">
            @foreach ($orders as $order)
                @php($active = $order->id === $current->id)
                <button type="button" wire:key="seg-{{ $order->id }}" wire:click="select({{ $order->supplier_id }})" aria-pressed="{{ $active ? 'true' : 'false' }}"
                    class="h-12 min-w-0 flex-1 truncate px-2 text-label focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary {{ $active ? 'bg-primary text-on-primary' : 'bg-surface text-fg' }}">{{ $order->supplier->name }} ({{ $order->items->count() }})</button>
            @endforeach
        </div>

        <section aria-labelledby="supplier-name" class="flex flex-col gap-4">
            <div class="flex flex-col gap-1">
                <h2 id="supplier-name" class="text-title">{{ $current->supplier->name }}</h2>
                <p class="text-body-sm text-fg-muted tabular-nums">{{ $current->supplier->whatsapp ? __('WhatsApp :number', ['number' => $current->supplier->whatsapp]) : __('No WhatsApp number') }}</p>
            </div>

            @error('quantity')
                <p class="flex items-start gap-1 text-body-sm text-danger"><x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}</p>
            @enderror

            <ul class="divide-y divide-line bg-surface">
                @foreach ($current->items as $item)
                    @php($moq = $current->supplier->min_order_qty)
                    @php($atMin = $item->quantity <= $moq)
                    <li wire:key="item-{{ $item->id }}" class="flex flex-col gap-2 p-4">
                        <p class="text-label">{{ $item->productUnit->product->name }}</p>
                        <div class="flex items-center justify-between gap-3">
                            <p class="text-body-sm text-fg-muted tabular-nums">{{ __('Minimum :count :unit', ['count' => angka($moq), 'unit' => $item->productUnit->name]) }} · {{ angka($item->quantity * $item->productUnit->factor).' '.$item->productUnit->product->units->firstWhere('factor', 1)->name }}</p>
                            <div class="flex items-center gap-2">
                                <button type="button" wire:click="setQuantity({{ $item->id }}, {{ $item->quantity - 1 }})" @disabled($atMin) aria-label="{{ __('Decrease quantity') }}"
                                    class="grid size-11 place-items-center rounded-md border border-line-strong bg-surface active:bg-surface-muted disabled:opacity-40"><x-icon.minus class="size-5" /></button>
                                <p class="min-w-16 text-center text-money-md tabular-nums" aria-live="polite">{{ angka($item->quantity) }} {{ $item->productUnit->name }}</p>
                                <button type="button" wire:click="setQuantity({{ $item->id }}, {{ $item->quantity + 1 }})" aria-label="{{ __('Increase quantity') }}"
                                    class="grid size-11 place-items-center rounded-md border border-line-strong bg-surface active:bg-surface-muted"><x-icon.plus class="size-5" /></button>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="flex flex-wrap gap-x-4">
                <button type="button" wire:click="confirmOrdered({{ $current->id }})" class="inline-flex h-12 items-center text-label text-primary underline underline-offset-4">{{ __('Mark as ordered') }}</button>
                <button type="button" wire:click="confirmDiscard({{ $current->id }})" class="inline-flex h-12 items-center text-label text-danger underline underline-offset-4">{{ __('Discard draft') }}</button>
            </div>
        </section>
    @endif

    @if ($confirming)
        @if ($confirmingKind === 'order')
            <x-confirm-sheet :title="__('Mark as ordered?')" :confirm="__('Mark as ordered')" :action="'markOrdered('.$confirming->id.')'" :danger="false">
                {{ __('The quantities are added to on-order stock. This cannot be undone.') }}
            </x-confirm-sheet>
        @else
            <x-confirm-sheet :title="__('Discard this draft?')" :confirm="__('Discard draft')" :action="'discard('.$confirming->id.')'">
                {{ __('The draft order is deleted. The restock advice stays.') }}
            </x-confirm-sheet>
        @endif
    @endif
</div>
