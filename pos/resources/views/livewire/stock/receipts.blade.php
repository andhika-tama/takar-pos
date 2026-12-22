<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Record goods received') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    {{-- MRG-1: a warning only. Takar never changes a price itself. --}}
    @if ($warnings)
        <div role="status" class="flex items-start gap-2 rounded-md bg-warning-subtle p-3 text-body text-warning">
            <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />
            <div class="flex-1">
                <p class="text-label">{{ __('Low margin') }}</p>
                <ul class="flex flex-col gap-1">
                    @foreach ($warnings as $warning)
                        <li wire:key="warning-{{ $loop->index }}">{{ __(':product (:unit): margin :margin. To keep the minimum, sell at :price or more.', ['product' => $warning['product'], 'unit' => $warning['unit'], 'margin' => $warning['margin'], 'price' => rupiah($warning['suggested'])]) }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    @if ($receipts->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No goods received yet.') }}</p>
    @else
        <h2 class="text-title">{{ __('Latest receipts') }}</h2>
        <ul class="divide-y divide-line bg-surface">
            @foreach ($receipts as $receipt)
                <li wire:key="receipt-{{ $receipt->id }}" class="flex min-h-14 items-center justify-between gap-3 px-4 py-2">
                    <div>
                        <p class="text-label">{{ $receipt->supplier->name }}</p>
                        <p class="text-body-sm text-fg-muted">
                            {{ waktu($receipt->created_at, $timeZone) }} · {{ __(':count lines', ['count' => $receipt->items->count()]) }}
                        </p>
                    </div>
                    <p class="text-label tabular-nums">{{ rupiah($receipt->items->sum(fn ($item) => $item->quantity * $item->unit_cost)) }}</p>
                </li>
            @endforeach
        </ul>
    @endif

    {{-- A full-screen view on phones, a 480 px panel on the right from 1024 px. --}}
    @if ($showForm)
        <div class="fixed inset-0 z-30 hidden bg-scrim lg:block"></div>
        <form wire:submit="save" role="dialog" aria-modal="true" aria-labelledby="receipt-form-title"
            x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancel()"
            class="fixed inset-0 z-40 flex flex-col bg-surface lg:left-auto lg:w-120 lg:border-l lg:border-line-strong">
            <div class="flex h-14 shrink-0 items-center gap-2 border-b border-line px-2">
                <button type="button" wire:click="cancel" aria-label="{{ __('Back') }}" class="grid size-11 place-items-center rounded-md">
                    <x-icon.arrow-left class="size-6" />
                </button>
                <h2 id="receipt-form-title" class="text-title">{{ __('Record goods received') }}</h2>
            </div>

            <div class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
                <x-select name="supplier_id" :label="__('Supplier')" wire:model="supplier_id">
                    <option value="">{{ __('Choose a supplier') }}</option>
                    @foreach ($suppliers as $supplier)
                        <option value="{{ $supplier->id }}" wire:key="supplier-option-{{ $supplier->id }}">{{ $supplier->name }}</option>
                    @endforeach
                </x-select>
                @if ($suppliers->isEmpty())
                    <p class="-mt-2 text-body-sm text-fg-muted">
                        {{ __('There are no suppliers yet.') }}
                        <a href="{{ route('suppliers') }}" class="text-primary underline underline-offset-4">{{ __('Add a supplier first.') }}</a>
                    </p>
                @endif

                {{-- CAT-6: narrows every line's product choice; a scan fills the next line. --}}
                <x-product-search :capped="$capped" />

                {{-- UNIT-5: any unit; stock rises by quantity × the unit's size, and the cost per base unit is set. --}}
                <fieldset class="flex flex-col gap-3">
                    <legend class="pb-1 text-title">{{ __('Goods') }}</legend>
                    @foreach ($lines as $i => $line)
                        <div wire:key="line-{{ $i }}" class="flex flex-col gap-3 rounded-lg border border-line p-3">
                            <x-select :name="'lines.'.$i.'.product_unit_id'" :label="__('Product and unit')" wire:model="lines.{{ $i }}.product_unit_id">
                                <option value="">{{ __('Choose a product') }}</option>
                                @foreach ($products as $product)
                                    <optgroup label="{{ $product->name }}" wire:key="line-{{ $i }}-product-{{ $product->id }}">
                                        @foreach ($product->units as $unit)
                                            <option value="{{ $unit->id }}">
                                                {{ $unit->name }}@if ($unit->factor > 1) ({{ angka($unit->factor) }} {{ $product->units->first()->name }})@endif
                                            </option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </x-select>
                            <div class="grid grid-cols-2 items-end gap-3">
                                <x-field :name="'lines.'.$i.'.quantity'" :label="__('Quantity')" wire:model="lines.{{ $i }}.quantity" inputmode="numeric" autocomplete="off" />
                                <x-field :name="'lines.'.$i.'.unit_cost'" money :label="__('Cost per unit')" wire:model="lines.{{ $i }}.unit_cost" inputmode="numeric" autocomplete="off" />
                            </div>
                            @if (count($lines) > 1)
                                <div>
                                    <button type="button" wire:click="removeLine({{ $i }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">
                                        {{ __('Remove line') }}
                                    </button>
                                </div>
                            @endif
                        </div>
                    @endforeach
                    <div>
                        <button type="button" wire:click="addLine"
                            class="inline-flex h-12 items-center gap-2 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">
                            <x-icon.plus class="size-5" />{{ __('Add line') }}
                        </button>
                    </div>
                </fieldset>
            </div>

            <div class="shrink-0 border-t border-line bg-surface pb-safe shadow-sheet">
                <div class="flex h-20 items-center px-4">
                    <button type="submit" class="h-12 w-full rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong">
                        {{ __('Save') }}
                    </button>
                </div>
            </div>
        </form>
    @endif
</div>
