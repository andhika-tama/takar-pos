{{-- Opening another draft removes the button that was pressed, so focus moves into the draft. --}}
<div class="flex flex-col gap-6" x-data x-on:draft-opened="$nextTick(() => $el.querySelector('#supplier-name')?.focus())">
    <x-page-head :title="__('Restock')" :sub="__('Drafts come from the restock advice. Send one to the supplier on WA, then mark it as ordered.')" />

    @if ($orders->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No draft orders. Set quantities on the restock advice and press Create order.') }}</p>
        <a href="{{ route('restock') }}" class="tk-btn tk-btn--ghost self-start px-0">{{ __('Restock advice') }}</a>
    @endif

    {{-- One draft open, the others one line each, so there is one primary button and one sticky bar. --}}
    @foreach ($orders as $order)
        @if ($order->id !== $current->id)
            <button type="button" wire:key="order-{{ $order->id }}" wire:click="select({{ $order->supplier_id }})" aria-expanded="false"
                class="tk-card flex w-full items-center gap-3 px-5 py-4 text-left">
                <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.truck class="ic-sm" /></span>
                <span class="min-w-0 flex-1">
                    <span class="tk-card__title block">{{ $order->supplier->name }} <span class="tk-badge tk-badge--neutral">{{ __('Draft') }}</span></span>
                    <span class="block text-body-sm text-fg-muted">{{ __(':count products', ['count' => angka($order->items->count())]) }} · {{ rupiah($cost[$order->id]) }}</span>
                </span>
                <x-icon.chevron-down class="ic-sm" />
            </button>
        @else
            @php($supplier = $order->supplier)
            @php($waNumber = \App\Rules\WhatsAppNumber::normalize((string) $supplier->whatsapp))
            {{-- From 1024 px: items left, message right. No overflow-hidden: it would stop the sticky bar. --}}
            <section wire:key="order-{{ $order->id }}" aria-labelledby="supplier-name" class="tk-card flex flex-col lg:grid lg:grid-cols-2 lg:grid-rows-[auto_auto_auto_1fr]">
                <div class="flex flex-wrap items-center gap-3 px-5 py-4 lg:col-span-2">
                    <span class="tk-attn__icon tk-attn__icon--primary"><x-icon.truck class="ic-sm" /></span>
                    <div class="min-w-50 flex-1">
                        <h2 id="supplier-name" tabindex="-1" class="tk-card__title">{{ $supplier->name }} <span class="tk-badge tk-badge--neutral">{{ __('Draft') }}</span></h2>
                        <p class="text-body-sm text-fg-muted">
                            {{ $supplier->whatsapp ? __('WA :number', ['number' => \App\Rules\WhatsAppNumber::local($supplier->whatsapp)]) : __('No WhatsApp number') }}
                            · {{ __('minimum :count purchase units per product', ['count' => angka($supplier->min_order_qty)]) }}
                            · {{ $supplier->lead_time_days === null ? __('Lead time not set') : __('usually delivers in :days days', ['days' => $supplier->lead_time_days]) }}
                        </p>
                    </div>
                    <button type="button" wire:click="confirmDiscard({{ $order->id }})" class="tk-btn tk-btn--ghost text-danger">{{ __('Discard draft') }}</button>
                </div>

                <div class="border-t border-line lg:col-start-1 lg:row-span-3 lg:row-start-2">
                    @error('quantity')
                        <p role="alert" class="tk-field__error px-5 pt-3"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                    @enderror
                    <ul class="divide-y divide-line">
                        @foreach ($order->items as $item)
                            @php($moq = $supplier->min_order_qty)
                            @php($atMin = $item->quantity <= $moq)
                            <li wire:key="item-{{ $item->id }}" class="flex flex-wrap items-center justify-between gap-3 px-5 py-2.5">
                                <div class="min-w-40 flex-1">
                                    <p class="font-semibold">{{ $item->productUnit->product->name }}</p>
                                    <p class="text-body-sm text-fg-muted">{{ __('Minimum :count :unit', ['count' => angka($moq), 'unit' => $item->productUnit->name]) }}</p>
                                </div>
                                <div class="tk-stepper">
                                    <button type="button" wire:click="setQuantity({{ $item->id }}, {{ $item->quantity - 1 }})" @disabled($atMin)
                                        aria-label="{{ __('Decrease quantity of :name', ['name' => $item->productUnit->product->name]) }}" class="disabled:opacity-40"><x-icon.minus class="ic-sm" /></button>
                                    <output class="min-w-24 text-body-sm font-bold">{{ angka($item->quantity) }} {{ $item->productUnit->name }}{{ $item->productUnit->factor > 1 ? ' ('.angka($item->quantity * $item->productUnit->factor).')' : '' }}</output>
                                    <button type="button" wire:click="setQuantity({{ $item->id }}, {{ $item->quantity + 1 }})"
                                        aria-label="{{ __('Increase quantity of :name', ['name' => $item->productUnit->product->name]) }}"><x-icon.plus class="ic-sm" /></button>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex items-center justify-between border-t border-line px-5 py-3.5">
                        <span class="text-fg-muted">{{ __('Estimated') }}</span>
                        <b class="text-money-md">{{ rupiah($cost[$order->id]) }}</b>
                    </div>
                </div>

                <div class="flex flex-col gap-3 border-t border-line bg-canvas px-5 pt-4 pb-3 lg:col-start-2 lg:row-start-2 lg:border-l">
                    <h3 class="text-body-sm font-bold">{{ __('Message preview') }}</h3>
                    {{-- orderText() fills this in the browser; the key changes with the order so Livewire replaces it after an edit. --}}
                    <pre wire:key="preview-{{ md5($orderJson) }}" x-data="orderPreview" x-text="text()" data-order="{{ $orderJson }}" class="whitespace-pre-wrap break-words rounded-lg rounded-br-sm bg-success-subtle px-3.5 py-3 font-sans text-body-sm text-fg"></pre>
                </div>

                {{-- Stuck above the bottom menu on phones (-bottom-4 cancels the page's padding). Without a valid number
                     Salin is the primary button. --}}
                <div class="sticky -bottom-4 z-10 flex gap-2 border-t border-line bg-surface px-5 pt-3 pb-6 lg:static lg:pb-3 lg:col-start-2 lg:row-start-3 lg:border-t-0 lg:border-l lg:bg-canvas">
                    @if ($waNumber)
                        <button type="button" wire:key="send-{{ md5($orderJson) }}" data-wa-number="{{ $waNumber }}" data-wa-order="{{ $orderJson }}"
                            class="tk-btn tk-btn--primary max-lg:flex-1">
                            <x-icon.message-circle class="ic-sm" />{{ __('Send on WA') }}
                        </button>
                    @endif
                    <button type="button" wire:key="copy-{{ md5($orderJson) }}" data-copy-order="{{ $orderJson }}" data-copied="{{ __('Copied') }}" data-failed="{{ __('Could not copy') }}"
                        class="tk-btn {{ $waNumber ? 'tk-btn--secondary' : 'tk-btn--primary' }} max-lg:flex-1">
                        <x-icon.copy class="ic-sm" /><span data-copy-label>{{ __('Copy') }}</span>
                    </button>
                </div>

                <div class="flex flex-col items-start gap-3 rounded-b-lg bg-canvas px-5 pt-1 pb-4 lg:rounded-bl-none lg:col-start-2 lg:row-start-4 lg:border-l lg:border-line">
                    <p class="text-body-sm text-fg-muted">{{ __('Once it is sent, mark it as ordered so the quantities count as stock on the way.') }}</p>
                    <button type="button" wire:click="confirmOrdered({{ $order->id }})" class="tk-btn tk-btn--secondary"><x-icon.check class="ic-sm" />{{ __('Mark as ordered') }}</button>
                </div>
            </section>
        @endif
    @endforeach

    @foreach ($ordered as $order)
        <section wire:key="ordered-{{ $order->id }}" class="tk-card flex flex-wrap items-center gap-3 px-5 py-4">
            <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.truck class="ic-sm" /></span>
            <div class="min-w-50 flex-1">
                <h2 class="tk-card__title">{{ $order->supplier->name }} <span class="tk-badge tk-badge--neutral">{{ __('Ordered') }}</span></h2>
                <p class="text-body-sm text-fg-muted">
                    {{ __(':count products', ['count' => angka($order->items->count())]) }} · {{ __('estimated :amount', ['amount' => rupiah($cost[$order->id])]) }}
                    · {{ __('ordered :at', ['at' => waktu($order->ordered_at, $timeZone)]) }}
                </p>
            </div>
            <a href="{{ route('stock.receipts') }}" class="tk-btn tk-btn--secondary"><x-icon.package-plus class="ic-sm" />{{ __('Record goods received') }}</a>
        </section>
    @endforeach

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
