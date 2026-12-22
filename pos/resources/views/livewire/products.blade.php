<div class="flex flex-col gap-4 lg:gap-6">
    @php
        $chips = ['' => __('All'), 'perlu' => __('Needs a look'), 'menipis' => __('Running low'), 'habis' => __('Out of stock'),
            'margin' => __('Low margin'), 'promo' => __('Promo'), 'nonaktif' => __('Inactive')];
    @endphp
    <x-page-head :title="__('Stock')" :sub="__(':count active products · stock value (cost) :amount', ['count' => angka($counts['']), 'amount' => rupiah($stockValue)])">
        <x-slot:actions>
            <a href="{{ route('stock.receipts') }}" class="tk-btn tk-btn--secondary max-lg:hidden"><x-icon.download class="ic-sm" />{{ __('Goods received') }}</a>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:bg-transparent max-lg:px-0 max-lg:text-fg">
                <x-icon.plus class="ic-sm max-lg:size-6" /><span class="max-lg:sr-only">{{ __('Add product') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    <div class="flex flex-wrap items-center gap-3 max-lg:-mx-4 max-lg:-mt-4 max-lg:bg-surface max-lg:px-4 max-lg:py-3">
        <x-product-search class="w-full lg:w-90" :placeholder="__('Search name, barcode, category')" />

        <div class="tk-chips max-w-full" role="group" aria-label="{{ __('Filter') }}">
            @foreach ($chips as $value => $label)
                {{-- Promo and Nonaktif only when there are any; "Perlu dicek" is the phone's menipis and habis together. --}}
                @continue(in_array($value, ['promo', 'nonaktif'], true) && ! $counts[$value] && $activeFilter !== $value)
                @php
                    $phoneOnly = $value === 'perlu' && $activeFilter !== 'perlu';
                    $phoneLast = in_array($value, ['menipis', 'habis', 'promo', 'nonaktif'], true);
                    $countClass = $value === 'perlu' ? '' : 'max-lg:hidden';
                @endphp
                <button type="button" wire:key="filter-{{ $value }}" wire:click="$set('filter', '{{ $value }}')" aria-pressed="{{ $activeFilter === $value ? 'true' : 'false' }}"
                    class="tk-chip {{ $phoneOnly ? 'lg:hidden' : '' }} {{ $phoneLast ? 'max-lg:order-last' : '' }}">
                    {{ $label }}<span class="{{ $countClass }}"> · {{ angka($counts[$value]) }}</span>
                </button>
            @endforeach
        </div>

        <a href="{{ route('exports.stock') }}" class="tk-btn tk-btn--ghost ml-auto max-lg:hidden"><x-icon.download class="ic-sm" />{{ __('Download Excel') }}</a>
    </div>

    @if ($products->isEmpty())
        <x-empty icon="package" :title="$search !== '' ? __('No product matches. Check the spelling, or scan its barcode.') : ($activeFilter === '' ? __('No products yet.') : __('No products match.'))" />
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. The name's button covers the whole row. --}}
        <div class="tk-card overflow-hidden max-lg:-mx-4 max-lg:-mt-4 max-lg:rounded-none max-lg:border-x-0">
            <div class="overflow-x-auto">
                <table class="tk-table max-lg:block">
                    <thead class="sr-only lg:not-sr-only">
                        <tr>
                            <th scope="col">{{ __('Product') }}</th>
                            <th scope="col">{{ __('Unit') }}</th>
                            <th scope="col" class="r">{{ __('Sell price') }}</th>
                            <th scope="col" class="r">{{ __('Cost') }}</th>
                            <th scope="col" class="r">{{ __('Margin') }}</th>
                            <th scope="col" class="r">{{ __('Stock') }}</th>
                            <th scope="col" class="r">{{ __('Sold/week') }}</th>
                            <th scope="col"><span class="sr-only">{{ __('Open') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="max-lg:block">
                        @foreach ($products as $product)
                            @php
                                $base = $product->units->first();
                                $barcode = $product->units->firstWhere('barcode', '!=', null)?->barcode;
                                // The base unit's margin; when a unit is below the minimum, that unit's.
                                $flag = $flagged[$product->id][0] ?? null;
                                $margin = $flag ? \App\Support\MarginGuard::percent($flag['margin_bp'])
                                    : ($base->sell_price > 0 ? \App\Support\MarginGuard::percent(\App\Support\MarginGuard::marginBp($base->sell_price, $product->cost_price)) : '—');
                                if ($flag && $flag['unit'] !== $base->name) {
                                    $margin = $flag['unit'].' '.$margin;
                                }
                                $onHand = angka($product->stock_on_hand).' '.$base->name;
                            @endphp
                            <tr wire:key="product-{{ $product->id }}" class="relative flex items-center gap-3 px-4 py-3 max-lg:border-b max-lg:border-line lg:table-row lg:p-0">
                                <td class="min-w-0 flex-1 max-lg:border-0 max-lg:p-0">
                                    <button type="button" wire:click="edit({{ $product->id }})" class="cursor-pointer text-left font-semibold after:absolute after:inset-0">{{ $product->name }}</button>
                                    @if ($product->deactivated_at)
                                        <span class="tk-badge tk-badge--neutral">{{ __('Inactive') }}</span>
                                    @endif
                                    <span class="hidden text-[13px] text-fg-muted lg:block">{{ $product->category->name }}@if ($barcode) · {{ $barcode }}@endif</span>
                                    <span class="block text-body-sm text-fg-muted lg:hidden">{{ rupiah($base->sell_price) }} · {{ __('margin :percent', ['percent' => $margin]) }}@if ($flag) · {{ __('Low margin') }}@endif</span>
                                </td>
                                <td class="hidden text-fg-muted lg:table-cell">{{ $product->units->map(fn ($unit) => $unit->factor > 1 ? $unit->name.' '.angka($unit->factor) : $unit->name)->implode(' · ') }}</td>
                                <td class="r hidden whitespace-nowrap lg:table-cell"><span class="text-money-sm">{{ rupiah($base->sell_price) }}</span></td>
                                <td class="r hidden whitespace-nowrap text-fg-muted lg:table-cell">{{ rupiah($product->cost_price) }}</td>
                                <td class="r hidden whitespace-nowrap lg:table-cell">
                                    @if ($flag)
                                        <span class="tk-badge tk-badge--warning"><x-icon.trending-down class="ic-xs" />{{ $margin }}<span class="sr-only">{{ __('Low margin') }}</span></span>
                                    @else
                                        {{ $margin }}
                                    @endif
                                </td>
                                <td class="r whitespace-nowrap max-lg:border-0 max-lg:p-0">
                                    {{-- STK-5: the badge carries the word. --}}
                                    @if ($product->stock_on_hand <= 0)
                                        <span class="tk-badge tk-badge--danger"><x-icon.circle-x class="ic-xs" />{{ __('Out of stock') }}</span>
                                    @elseif ($product->stock_on_hand <= $product->low_stock_threshold)
                                        <span class="tk-badge tk-badge--warning"><x-icon.triangle-alert class="ic-xs" />{{ __('Running low') }} · {{ $onHand }}</span>
                                    @else
                                        <span class="max-lg:font-bold">{{ $onHand }}</span>
                                    @endif
                                </td>
                                <td class="r hidden lg:table-cell">{{ angka($weekly[$product->id] ?? 0) }}</td>
                                <td class="r max-lg:border-0 max-lg:p-0"><x-icon.chevron-right class="ic-sm inline text-fg-muted lg:text-fg" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line px-4 py-3 text-body-sm">
                <span class="text-fg-muted">{{ __(':from–:to of :total products', ['from' => angka($products->firstItem()), 'to' => angka($products->lastItem()), 'total' => angka($products->total())]) }}</span>
                {{ $products->links('partials.pagination') }}
            </div>
        </div>
    @endif

    <a href="{{ route('exports.stock') }}" class="tk-btn tk-btn--secondary lg:hidden"><x-icon.download class="ic-sm" />{{ __('Download Excel') }}</a>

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
                <div class="flex h-20 items-center gap-2 px-4">
                    @if ($editing?->deactivated_at)
                        <button type="button" wire:click="activate({{ $editing->id }})" class="tk-btn tk-btn--secondary">{{ __('Activate') }}</button>
                    @elseif ($editing)
                        {{-- CAT-4: the label says what will happen. --}}
                        <button type="button" wire:click="confirmRemove({{ $editing->id }})" class="tk-btn tk-btn--ghost text-danger">{{ $used ? __('Deactivate') : __('Delete') }}</button>
                    @endif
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
