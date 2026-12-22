<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Adjust stock') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    @if ($adjustments->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No adjustments yet.') }}</p>
    @else
        <h2 class="text-title">{{ __('Latest adjustments') }}</h2>
        <ul class="divide-y divide-line bg-surface">
            @foreach ($adjustments as $adjustment)
                <li wire:key="adjustment-{{ $adjustment->id }}" class="flex min-h-14 items-center justify-between gap-3 px-4 py-2">
                    <div>
                        <p class="text-label">{{ $adjustment->product->name }}</p>
                        <p class="text-body-sm text-fg-muted">{{ $adjustment->reason }}</p>
                        <p class="text-body-sm text-fg-muted">{{ waktu($adjustment->created_at, $timeZone) }} · {{ $adjustment->user->name }}</p>
                    </div>
                    <p class="shrink-0 text-label tabular-nums">
                        {{ $adjustment->quantity > 0 ? '+' : '−' }}{{ angka(abs($adjustment->quantity)) }} {{ $adjustment->product->units->first()->name }}
                    </p>
                </li>
            @endforeach
        </ul>
    @endif

    {{-- A full-screen view on phones, a 480 px panel on the right from 1024 px. --}}
    @if ($showForm)
        @php($selected = $products->firstWhere('id', (int) $product_id))
        @php($unitName = $selected?->units->first()->name ?? 'pcs')
        <div class="fixed inset-0 z-30 hidden bg-scrim lg:block"></div>
        <form wire:submit="save" role="dialog" aria-modal="true" aria-labelledby="adjustment-form-title"
            x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancel()"
            class="fixed inset-0 z-40 flex flex-col bg-surface lg:left-auto lg:w-120 lg:border-l lg:border-line-strong">
            <div class="flex h-14 shrink-0 items-center gap-2 border-b border-line px-2">
                <button type="button" wire:click="cancel" aria-label="{{ __('Back') }}" class="grid size-11 place-items-center rounded-md">
                    <x-icon.arrow-left class="size-6" />
                </button>
                <h2 id="adjustment-form-title" class="text-title">{{ __('Adjust stock') }}</h2>
            </div>

            <div class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
                <x-product-search :capped="$capped" />

                <div class="flex flex-col gap-1">
                    <x-select name="product_id" :label="__('Product')" wire:model.live="product_id">
                        <option value="">{{ __('Choose a product') }}</option>
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}" wire:key="product-option-{{ $product->id }}">{{ $product->name }}</option>
                        @endforeach
                    </x-select>
                    @if ($selected)
                        <p class="text-body-sm text-fg-muted tabular-nums">{{ __('On hand now: :count :unit', ['count' => angka($selected->stock_on_hand), 'unit' => $unitName]) }}</p>
                    @endif
                </div>

                {{-- Segmented control: a phone number keyboard often has no minus sign. --}}
                <fieldset class="flex flex-col gap-1">
                    <legend class="pb-1 text-label">{{ __('Change') }}</legend>
                    <div class="grid grid-cols-2 overflow-hidden rounded-md border border-line-strong">
                        <label class="flex h-12 cursor-pointer items-center justify-center gap-2 text-label has-checked:bg-primary has-checked:text-on-primary has-focus-visible:outline-3 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary">
                            <input type="radio" name="direction" value="add" wire:model="direction" class="sr-only">
                            <x-icon.plus class="size-5" />{{ __('Add') }}
                        </label>
                        <label class="flex h-12 cursor-pointer items-center justify-center gap-2 border-l border-line-strong text-label has-checked:bg-primary has-checked:text-on-primary has-focus-visible:outline-3 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary">
                            <input type="radio" name="direction" value="remove" wire:model="direction" class="sr-only">
                            <x-icon.minus class="size-5" />{{ __('Remove') }}
                        </label>
                    </div>
                </fieldset>

                <x-field name="quantity" :label="__('Quantity, in :unit', ['unit' => $unitName])" wire:model="quantity" inputmode="numeric" autocomplete="off" />
                <x-field name="reason" :label="__('Reason')" wire:model="reason" autocomplete="off" />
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
