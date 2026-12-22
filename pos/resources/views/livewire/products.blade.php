<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Add product') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    <div class="flex flex-wrap gap-3">
        <a href="{{ route('exports.stock') }}" class="inline-flex h-12 items-center gap-2 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">{{ __('Download Excel') }}</a>
    </div>

    <x-product-search />

    @if ($products->isEmpty())
        <p class="text-body text-fg-muted">{{ $search === '' ? __('No products yet.') : __('No product matches. Check the spelling, or scan its barcode.') }}</p>
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. --}}
        <table class="w-full bg-surface">
            <thead class="sr-only lg:not-sr-only">
                <tr class="bg-surface-muted text-left text-body-sm">
                    <th scope="col" class="h-11 px-4">{{ __('Name') }}</th>
                    <th scope="col" class="px-4">{{ __('Category') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Units and sell prices') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Stock') }}</th>
                    <th scope="col" class="px-4">{{ __('Status') }}</th>
                    <th scope="col" class="px-4"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($products as $product)
                    <tr wire:key="product-{{ $product->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 p-4 lg:table-row lg:p-0">
                        <td class="w-full text-label lg:h-11 lg:w-auto lg:px-4">{{ $product->name }}</td>
                        <td class="text-body-sm text-fg-muted lg:px-4">{{ $product->category->name }}</td>
                        <td class="w-full text-body-sm tabular-nums lg:w-auto lg:px-4 lg:text-right">
                            @foreach ($product->units as $unit)
                                <span class="block">
                                    {{ $unit->name }}@if ($unit->factor > 1) ({{ angka($unit->factor) }} {{ $product->units->first()->name }})@endif
                                    · {{ rupiah($unit->sell_price) }}
                                </span>
                            @endforeach
                        </td>
                        <td class="flex flex-wrap items-center gap-2 text-body-sm tabular-nums lg:table-cell lg:px-4 lg:text-right">
                            <span><span class="lg:hidden">{{ __('Stock') }}: </span>{{ angka($product->stock_on_hand) }} {{ $product->units->first()->name }}</span>
                            <x-low-stock-badge :product="$product" class="lg:ml-2" />
                        </td>
                        <td class="lg:px-4">
                            @if ($product->deactivated_at)
                                <span class="inline-flex items-center gap-1 rounded-sm bg-surface-muted px-2 py-0.5 text-body-sm text-fg">
                                    <x-icon.info class="size-4" />{{ __('Inactive') }}
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 rounded-sm bg-success-subtle px-2 py-0.5 text-body-sm text-success">
                                    <x-icon.circle-check class="size-4" />{{ __('Active') }}
                                </span>
                            @endif
                        </td>
                        <td class="w-full pt-1 lg:w-auto lg:px-4 lg:py-1">
                            <div class="flex gap-2 lg:justify-end">
                                <button type="button" wire:click="edit({{ $product->id }})"
                                    class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                    {{ __('Edit') }}
                                </button>
                                @if ($product->deactivated_at)
                                    <button type="button" wire:click="activate({{ $product->id }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                        {{ __('Activate') }}
                                    </button>
                                @else
                                    {{-- CAT-4: the label says what will happen. --}}
                                    <button type="button" wire:click="confirmRemove({{ $product->id }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                        {{ $product->has_moves || $product->has_sales || $product->has_orders ? __('Deactivate') : __('Delete') }}
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        {{ $products->links('partials.pagination') }}
    @endif

    {{-- Create or edit: a full-screen view on phones, a 480 px panel on the right from 1024 px. --}}
    @if ($showForm)
        <div class="fixed inset-0 z-30 hidden bg-scrim lg:block"></div>
        <form wire:submit="save" role="dialog" aria-modal="true" aria-labelledby="product-form-title"
            x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancel()"
            class="fixed inset-0 z-40 flex flex-col bg-surface lg:left-auto lg:w-120 lg:border-l lg:border-line-strong">
            <div class="flex h-14 shrink-0 items-center gap-2 border-b border-line px-2">
                <button type="button" wire:click="cancel" aria-label="{{ __('Back') }}" class="grid size-11 place-items-center rounded-md">
                    <x-icon.arrow-left class="size-6" />
                </button>
                <h2 id="product-form-title" class="text-title">{{ $editingId ? __('Edit product') : __('Add product') }}</h2>
            </div>

            <div class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
                <x-field name="name" :label="__('Name')" wire:model="name" autocomplete="off" />

                <x-select name="category_id" :label="__('Category')" wire:model="category_id">
                    <option value="">{{ __('Choose a category') }}</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" wire:key="category-option-{{ $category->id }}">{{ $category->name }}</option>
                    @endforeach
                </x-select>
                @if ($categories->isEmpty())
                    <p class="-mt-2 text-body-sm text-fg-muted">
                        {{ __('There are no categories yet.') }}
                        <a href="{{ route('categories') }}" class="text-primary underline underline-offset-4">{{ __('Add a category first.') }}</a>
                    </p>
                @endif

                <x-select name="supplier_id" :label="__('Supplier (optional)')" wire:model="supplier_id">
                    <option value="">{{ __('No supplier') }}</option>
                    @foreach ($suppliers as $supplier)
                        <option value="{{ $supplier->id }}" wire:key="supplier-option-{{ $supplier->id }}">{{ $supplier->name }}</option>
                    @endforeach
                </x-select>

                <x-field name="cost_price" money :label="__('Cost price per :unit', ['unit' => $units[0]['name'] ?? ''])" wire:model="cost_price" inputmode="numeric" autocomplete="off" />
                <x-field name="low_stock_threshold" :label="__('Low stock from, in :unit', ['unit' => $units[0]['name'] ?? ''])" wire:model="low_stock_threshold" inputmode="numeric" autocomplete="off" />

                {{-- UNIT-1: row 0 is the base unit (factor 1); larger units hold a whole number of it. --}}
                <fieldset class="flex flex-col gap-3">
                    <legend class="pb-1 text-title">{{ __('Units') }}</legend>
                    @foreach ($units as $i => $unit)
                        <div wire:key="unit-{{ $i }}" class="flex flex-col gap-3 rounded-lg border border-line p-3">
                            <p class="text-label">{{ $i === 0 ? __('Base unit') : __('Larger unit') }}</p>
                            <div class="grid grid-cols-2 gap-3">
                                <x-field :name="'units.'.$i.'.name'" :label="__('Unit name')" wire:model.live.blur="units.{{ $i }}.name" autocomplete="off" />
                                @if ($i === 0)
                                    <div class="flex flex-col gap-1">
                                        <p class="text-label">{{ __('Contains') }}</p>
                                        <p class="flex h-12 items-center text-body text-fg-muted">{{ __('1 (base)') }}</p>
                                    </div>
                                @else
                                    <x-field :name="'units.'.$i.'.factor'" :label="__('Contains (in :unit)', ['unit' => $units[0]['name'] ?? ''])"
                                        wire:model.live.blur="units.{{ $i }}.factor" inputmode="numeric" autocomplete="off" />
                                @endif
                            </div>
                            <x-field :name="'units.'.$i.'.sell_price'" money :label="__('Sell price')" wire:model="units.{{ $i }}.sell_price" inputmode="numeric" autocomplete="off" />

                            {{-- TIER-1: grosir prices, rising in quantity and falling in price; the server checks the order. --}}
                            <div class="flex flex-col gap-2">
                                <p class="text-label">{{ __('Grosir prices') }}</p>
                                <p class="-mt-1 text-body-sm text-fg-muted">{{ __('A lower price per :unit from a minimum quantity. At most 5.', ['unit' => $unit['name'] ?: '…']) }}</p>
                                @error('units.'.$i.'.tiers')
                                    <p class="flex items-start gap-1 text-body-sm text-danger"><x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}</p>
                                @enderror
                                @foreach (is_array($unit['tiers'] ?? null) ? $unit['tiers'] : [] as $j => $tier)
                                    <div wire:key="unit-{{ $i }}-tier-{{ $j }}" class="flex flex-col gap-1 border-t border-line pt-2">
                                        <div class="grid grid-cols-2 gap-3">
                                            <x-field :name="'units.'.$i.'.tiers.'.$j.'.min_qty'" :label="__('From quantity')"
                                                wire:model="units.{{ $i }}.tiers.{{ $j }}.min_qty" inputmode="numeric" autocomplete="off" />
                                            <x-field :name="'units.'.$i.'.tiers.'.$j.'.unit_price'" money :label="__('Price per :unit', ['unit' => $unit['name'] ?: '…'])"
                                                wire:model="units.{{ $i }}.tiers.{{ $j }}.unit_price" inputmode="numeric" autocomplete="off" />
                                        </div>
                                        <div class="flex justify-end">
                                            <button type="button" wire:click="removeTier({{ $i }}, {{ $j }})"
                                                class="h-12 px-3 text-label text-primary underline-offset-4 hover:underline">
                                                {{ __('Remove grosir price') }}
                                            </button>
                                        </div>
                                    </div>
                                @endforeach
                                @if (count(is_array($unit['tiers'] ?? null) ? $unit['tiers'] : []) < \App\Livewire\Products::MAX_TIERS)
                                    <div>
                                        <button type="button" wire:click="addTier({{ $i }})"
                                            class="inline-flex h-12 items-center gap-2 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">
                                            <x-icon.plus class="size-5" />{{ __('Add grosir price') }}
                                        </button>
                                    </div>
                                @endif
                            </div>

                            <x-field :name="'units.'.$i.'.barcode'" :label="__('Barcode (optional)')" wire:model="units.{{ $i }}.barcode" data-scan="fill" autocomplete="off" />
                            @if ($i > 0)
                                <div>
                                    <button type="button" wire:click="removeUnit({{ $i }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">
                                        {{ __('Remove unit') }}
                                    </button>
                                </div>
                            @endif
                        </div>
                    @endforeach
                    <div>
                        <button type="button" wire:click="addUnit"
                            class="inline-flex h-12 items-center gap-2 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">
                            <x-icon.plus class="size-5" />{{ __('Add unit') }}
                        </button>
                    </div>
                </fieldset>

                {{-- UNIT-4: restock advice and supplier orders use this unit. --}}
                <x-select name="purchase_factor" :label="__('Purchase unit')" wire:model="purchase_factor">
                    @foreach ($units as $i => $unit)
                        @if ($unit['factor'] !== '')
                            <option value="{{ $unit['factor'] }}" wire:key="purchase-option-{{ $i }}">{{ $unit['name'] ?: '…' }}</option>
                        @endif
                    @endforeach
                </x-select>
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

    @if ($confirming)
        @if ($confirming->hasHistory())
            <x-confirm-sheet :title="__('Deactivate :name?', ['name' => $confirming->name])" :confirm="__('Deactivate')" :action="'remove('.$confirming->id.')'">
                {{ __('This product has sales or stock history, so it is kept. It cannot be sold until you activate it again.') }}
            </x-confirm-sheet>
        @else
            <x-confirm-sheet :title="__('Delete :name?', ['name' => $confirming->name])" :confirm="__('Delete')" :action="'remove('.$confirming->id.')'">
                {{ __('The product, its units and their price history are deleted. This cannot be undone.') }}
            </x-confirm-sheet>
        @endif
    @endif
</div>
