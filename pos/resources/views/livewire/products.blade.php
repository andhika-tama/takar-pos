{{-- Leaving the form puts focus back on the row it came from, or on the heading when that row is gone. --}}
<div x-data x-on:product-form-closed="$nextTick(() => {
        const row = $el.querySelector('[data-product=&quot;' + $event.detail.id + '&quot;]');
        const to = row ?? $el.querySelector('h1');
        if (! row) to.tabIndex = -1;
        to.focus();
    })">
    @if (! $showForm)
        <div wire:key="product-list" class="flex flex-col gap-4 lg:gap-6">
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
                        @if ($activeFilter === $value) x-init="$nextTick(() => $el.scrollIntoView({ block: 'nearest', inline: 'nearest' }))" @endif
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
                {{-- relative: screen-reader texts are absolute and would otherwise widen the page past this scroller. --}}
                <div class="relative overflow-x-auto">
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
                                        <button type="button" wire:click="edit({{ $product->id }})" data-product="{{ $product->id }}" class="cursor-pointer text-left font-semibold after:absolute after:inset-0">{{ $product->name }}</button>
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
        </div>
    @else
        {{-- Create or edit: a page of its own in place of the list. A scan fills the focused barcode field. --}}
        @php
            $percent = fn (?int $bp) => $bp === null ? '—' : \App\Support\MarginGuard::percent($bp);
            $minimumText = str_replace(',0%', '%', \App\Support\MarginGuard::percent($minimum));
            $baseName = is_string($units[0]['name'] ?? null) ? $units[0]['name'] : '';
            $inactive = (bool) $editing?->deactivated_at;
            $tierCount = fn (array $unit) => is_array($unit['tiers'] ?? null) ? count($unit['tiers']) : 0;
        @endphp
        {{-- The page scrolls inside <main>, so opening the form starts it at the top with focus on the heading. --}}
        <div wire:key="product-form-page" x-data="productPicker" class="flex flex-col gap-4 lg:gap-6"
            x-init="$el.closest('main').scrollTo(0, 0); $nextTick(() => $el.querySelector('h1').focus({ preventScroll: true }))">
            <x-page-head :title="$editing?->name ?? __('Add product')" :sub="$editing ? __('Edit product') : null"
                :back="route('products')" :back-action="'cancel'" :back-label="__('Products')">
                <x-slot:actions>
                    @if ($editing && ! $inactive)
                        {{-- CAT-4: the label says what will happen. --}}
                        <button type="button" wire:click="confirmRemove({{ $editing->id }})" class="tk-btn tk-btn--ghost text-danger max-lg:hidden">{{ $used ? __('Deactivate') : __('Delete') }}</button>
                    @endif
                    <button type="button" wire:click="cancel" class="tk-btn tk-btn--secondary max-lg:hidden">{{ __('Cancel') }}</button>
                    <button type="submit" form="product-form" class="tk-btn tk-btn--primary max-lg:hidden">{{ __('Save') }}</button>
                </x-slot:actions>
            </x-page-head>

            {{-- Two columns only from 1440 px: below that the unit names, contents and prices no longer fit in the table. --}}
            <div class="grid grid-cols-1 items-start gap-4 {{ $editing ? 'min-[1440px]:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]' : '' }}">
                <form id="product-form" wire:submit="save" x-data="{ tierUnit: 0 }" class="flex min-w-0 flex-col gap-4">
                    <section class="tk-card overflow-hidden">
                        <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Basic info') }}</h2></div>
                        <div class="grid gap-4 px-5 pt-1 pb-5 sm:grid-cols-2">
                            <div class="sm:col-span-2"><x-field name="name" :label="__('Product name')" wire:model="name" autocomplete="off" /></div>
                            <div class="flex flex-col gap-1.5">
                                <x-select name="category_id" :label="__('Category')" wire:model="category_id">
                                    <option value="">{{ __('Choose a category') }}</option>
                                    @foreach ($categories as $category)
                                        <option value="{{ $category->id }}" wire:key="category-option-{{ $category->id }}">{{ $category->name }}</option>
                                    @endforeach
                                </x-select>
                                @if ($categories->isEmpty())
                                    <p class="tk-field__hint">
                                        {{ __('There are no categories yet.') }}
                                        <a href="{{ route('categories') }}" class="text-primary underline underline-offset-4">{{ __('Add a category first.') }}</a>
                                    </p>
                                @endif
                            </div>
                            <x-select name="supplier_id" :label="__('Supplier (optional)')" wire:model="supplier_id">
                                <option value="">{{ __('No supplier') }}</option>
                                @foreach ($suppliers as $supplier)
                                    <option value="{{ $supplier->id }}" wire:key="supplier-option-{{ $supplier->id }}">{{ $supplier->name }}</option>
                                @endforeach
                            </x-select>
                            {{-- CAT-4: only a product with history can be switched off; one without is deleted. --}}
                            @if ($editing && ($used || $inactive))
                                <button type="button" role="switch" aria-checked="{{ $inactive ? 'false' : 'true' }}"
                                    wire:click="{{ $inactive ? 'activate' : 'confirmRemove' }}({{ $editing->id }})"
                                    class="flex min-h-11 w-full cursor-pointer items-center justify-between gap-4 pt-1 text-left sm:col-span-2">
                                    <span>
                                        <b class="block">{{ __('Active') }}</b>
                                        <span class="text-body-sm text-fg-muted">{{ __('An inactive product does not show at the till. Its history is kept.') }}</span>
                                    </span>
                                    <span class="tk-switch"></span>
                                </button>
                            @endif
                        </div>
                    </section>

                    {{-- UNIT-1: row 0 is the base unit (factor 1); larger units hold a whole number of it. --}}
                    <section class="tk-card overflow-hidden">
                        <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Units and prices') }}</h2></div>
                        <table wire:loading.attr="inert" wire:target="removeUnit" class="tk-table max-lg:block lg:table-fixed">
                            <colgroup><col class="w-[20%]"><col class="w-[15%]"><col class="w-[22%]"><col class="w-[21%]"><col class="w-[12%]"><col class="w-[10%]"></colgroup>
                            <thead class="max-lg:hidden">
                                <tr>
                                    <th scope="col">{{ __('Unit') }}</th>
                                    <th scope="col">{{ __('Contains (:unit)', ['unit' => $baseName]) }}</th>
                                    <th scope="col" class="r">{{ __('Sell price') }}</th>
                                    <th scope="col" class="r">{{ __('Cost') }}</th>
                                    <th scope="col" class="r">{{ __('Margin') }}</th>
                                    <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                                </tr>
                            </thead>
                            @foreach ($units as $i => $unit)
                                <tbody wire:key="unit-{{ $i }}" class="max-lg:block max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-3">
                                    <tr class="max-lg:grid max-lg:grid-cols-2 max-lg:items-start max-lg:gap-3 *:max-lg:border-0 *:max-lg:p-0">
                                        <td class="lg:[&_label]:sr-only">
                                            <x-field :name="'units.'.$i.'.name'" :label="__('Unit name')" wire:model.live.blur="units.{{ $i }}.name" autocomplete="off" class="h-11" />
                                            @if ($i === 0)
                                                <span class="text-[13px] text-fg-muted">{{ __('Base unit') }}</span>
                                            @endif
                                        </td>
                                        <td class="lg:[&_label]:sr-only">
                                            @if ($i === 0)
                                                <p class="text-[15px] font-semibold lg:hidden">{{ __('Contains') }}</p>
                                                <p class="flex h-11 items-center text-fg-muted">{{ angka(1) }}</p>
                                            @else
                                                <x-field :name="'units.'.$i.'.factor'" :label="__('Contains (in :unit)', ['unit' => $baseName])"
                                                    wire:model.live.blur="units.{{ $i }}.factor" inputmode="numeric" autocomplete="off" class="h-11" />
                                            @endif
                                        </td>
                                        <td class="r lg:[&_label]:sr-only max-lg:text-left">
                                            <x-field :name="'units.'.$i.'.sell_price'" :label="__('Sell price')" wire:model.live.blur="units.{{ $i }}.sell_price"
                                                inputmode="numeric" autocomplete="off" class="h-11 font-semibold lg:text-right" />
                                        </td>
                                        <td class="r lg:[&_label]:sr-only max-lg:text-left">
                                            {{-- The cost is stored per base unit; a larger unit's is that times its content. --}}
                                            @if ($i === 0)
                                                <x-field name="cost_price" :label="__('Cost price per :unit', ['unit' => $baseName])" wire:model.live.blur="cost_price"
                                                    inputmode="numeric" autocomplete="off" class="h-11 font-semibold lg:text-right" />
                                            @else
                                                <p class="text-[15px] font-semibold lg:hidden">{{ __('Cost') }}</p>
                                                <p class="flex h-11 items-center text-fg-muted lg:justify-end">{{ $preview['units'][$i]['cost'] === null ? '—' : rupiah($preview['units'][$i]['cost']) }}</p>
                                            @endif
                                        </td>
                                        <td class="r max-lg:flex max-lg:items-center max-lg:gap-2">
                                            <span class="text-fg-muted lg:hidden">{{ __('Margin') }}</span>{{ $percent($preview['units'][$i]['margin']) }}
                                        </td>
                                        <td class="max-lg:text-right">
                                            @if ($i > 0)
                                                <button type="button" x-on:click="tierUnit = 0; const add = $el.closest('form').querySelector('[data-add-unit]'); $wire.removeUnit({{ $i }}).then(() => setTimeout(() => add.focus()))" aria-label="{{ __('Remove unit') }}" class="tk-iconbtn tk-iconbtn--plain text-fg-muted">
                                                    <x-icon.trash-2 class="ic-sm" />
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                    <tr class="max-lg:mt-3 max-lg:block">
                                        <td colspan="6" class="border-t-0 pt-0 max-lg:block max-lg:p-0">
                                            <x-field :name="'units.'.$i.'.barcode'" :label="__('Barcode (optional)')" wire:model="units.{{ $i }}.barcode" data-scan="fill" autocomplete="off" class="h-11" />
                                        </td>
                                    </tr>
                                </tbody>
                            @endforeach
                        </table>
                        <div class="flex flex-col gap-4 px-5 pt-3 pb-5">
                            <button type="button" wire:click="addUnit" data-add-unit class="tk-btn tk-btn--ghost self-start px-0"><x-icon.plus class="ic-sm" />{{ __('Add unit') }}</button>
                            @foreach ($preview['warnings'] as $warning)
                                <x-banner :tone="'warning'">
                                    <b>{{ __(':unit: margin :margin', ['unit' => $warning['unit'], 'margin' => $percent($warning['margin_bp'])]) }}</b>,
                                    {{ __('below the shop minimum of :minimum.', ['minimum' => $minimumText]) }}
                                    {{ __('To be safe, sell :unit for at least', ['unit' => $warning['unit']]) }} <b>{{ rupiah($warning['suggested_price']) }}</b>.
                                </x-banner>
                            @endforeach
                            <div class="grid items-start gap-4 sm:grid-cols-2">
                                {{-- UNIT-4: restock advice and supplier orders use this unit. --}}
                                <x-select name="purchase_factor" :label="__('Purchase unit from the supplier')" wire:model="purchase_factor">
                                    @foreach ($units as $i => $unit)
                                        @if ($unit['factor'] !== '')
                                            <option value="{{ $unit['factor'] }}" wire:key="purchase-option-{{ $i }}">{{ $unit['name'] ?: '…' }}@if ($i > 0 && is_numeric($unit['factor'])) ({{ angka((int) $unit['factor']) }} {{ $baseName }})@endif</option>
                                        @endif
                                    @endforeach
                                </x-select>
                                <x-field name="low_stock_threshold" :label="__('Low stock from')" :hint="__('In :unit. Used for the warning at the till and on Home.', ['unit' => $baseName])"
                                    wire:model="low_stock_threshold" inputmode="numeric" autocomplete="off" />
                            </div>
                        </div>
                    </section>

                    {{-- TIER-1: grosir prices per unit, rising in quantity and falling in price; the server checks the order. --}}
                    <section wire:loading.attr="inert" wire:target="removeUnit" class="tk-card overflow-hidden">
                        <div class="tk-card__head flex-wrap">
                            <h2 class="tk-card__title">{{ __('Grosir prices') }}</h2>
                            @if (count($units) > 1)
                                <div class="tk-seg max-w-full overflow-x-auto" role="group" aria-label="{{ __('Unit') }}">
                                    @foreach ($units as $i => $unit)
                                        <button type="button" wire:key="tier-tab-{{ $i }}" x-on:click="tierUnit = {{ $i }}" :aria-pressed="tierUnit === {{ $i }}" class="inline-flex items-center gap-1">
                                            {{ $unit['name'] ?: '…' }}
                                            @if ($errors->has('units.'.$i.'.tiers') || $errors->has('units.'.$i.'.tiers.*'))
                                                <x-icon.circle-x class="ic-xs text-danger" /><span class="sr-only">{{ __('Has errors') }}</span>
                                            @endif
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        @foreach ($units as $i => $unit)
                            @php($unitName = $unit['name'] ?: '…')
                            <div wire:key="tiers-{{ $i }}" data-tiers x-show="tierUnit === {{ $i }}">
                                <p class="-mt-1.5 px-5 pb-2 text-body-sm text-fg-muted">{{ __('A lower price per :unit from a minimum quantity. At most 5.', ['unit' => $unitName]) }}</p>
                                @error('units.'.$i.'.tiers')
                                    <p class="tk-field__error px-5 pb-2"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                                @enderror
                                @if ($tierCount($unit))
                                    <table wire:loading.attr="inert" wire:target="removeTier" class="tk-table max-lg:block lg:table-fixed">
                                        <colgroup><col class="w-[33%]"><col class="w-[26%]"><col class="w-[14%]"><col class="w-[17%]"><col class="w-[10%]"></colgroup>
                                        <thead class="max-lg:hidden">
                                            <tr>
                                                <th scope="col">{{ __('Quantity') }}</th>
                                                <th scope="col" class="r">{{ __('Price per :unit', ['unit' => $unitName]) }}</th>
                                                <th scope="col" class="r">{{ __('Margin') }}</th>
                                                <th scope="col"><span class="sr-only">{{ __('Status') }}</span></th>
                                                <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                                            </tr>
                                        </thead>
                                        <tbody class="max-lg:block">
                                            @foreach ($unit['tiers'] as $j => $tier)
                                                @php($line = $preview['units'][$i]['tiers'][$j])
                                                <tr wire:key="unit-{{ $i }}-tier-{{ $j }}" class="max-lg:grid max-lg:grid-cols-2 max-lg:items-center max-lg:gap-3 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-3 *:max-lg:border-0 *:max-lg:p-0">
                                                    <td class="lg:[&_label]:sr-only">
                                                        <div class="flex items-end gap-2 lg:items-center">
                                                            <span class="max-lg:hidden">{{ __('from') }}</span>
                                                            <div class="min-w-0 lg:w-18">
                                                                <x-field :name="'units.'.$i.'.tiers.'.$j.'.min_qty'" :label="__('From quantity')"
                                                                    wire:model="units.{{ $i }}.tiers.{{ $j }}.min_qty" inputmode="numeric" autocomplete="off" class="h-11" />
                                                            </div>
                                                            <span class="max-lg:hidden">{{ $unitName }}</span>
                                                        </div>
                                                    </td>
                                                    <td class="r lg:[&_label]:sr-only max-lg:text-left">
                                                        <x-field :name="'units.'.$i.'.tiers.'.$j.'.unit_price'" :label="__('Price per :unit', ['unit' => $unitName])"
                                                            wire:model.live.blur="units.{{ $i }}.tiers.{{ $j }}.unit_price" inputmode="numeric" autocomplete="off" class="h-11 font-semibold lg:text-right" />
                                                    </td>
                                                    <td class="r max-lg:flex max-lg:items-center max-lg:gap-2">
                                                        <span class="text-fg-muted lg:hidden">{{ __('Margin') }}</span>{{ $percent($line['margin']) }}
                                                    </td>
                                                    <td>
                                                        @if ($line['low'])
                                                            <span class="tk-badge tk-badge--warning"><x-icon.triangle-alert class="ic-xs" />{{ '< '.$minimumText }}<span class="sr-only">{{ __('Low margin') }}</span></span>
                                                        @endif
                                                    </td>
                                                    <td class="max-lg:col-span-2 max-lg:text-right">
                                                        <button type="button" x-on:click="const panel = $el.closest('[data-tiers]'); $wire.removeTier({{ $i }}, {{ $j }}).then(() => setTimeout(() => panel.querySelector('[data-add-tier]').focus()))" aria-label="{{ __('Remove grosir price') }}" class="tk-iconbtn tk-iconbtn--plain text-fg-muted">
                                                            <x-icon.trash-2 class="ic-sm" />
                                                        </button>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @endif
                                @if ($tierCount($unit) < \App\Livewire\Products::MAX_TIERS)
                                    <div class="px-5 pt-3 pb-4">
                                        <button type="button" wire:click="addTier({{ $i }})" data-add-tier class="tk-btn tk-btn--ghost px-0"><x-icon.plus class="ic-sm" />{{ __('Add grosir price') }}</button>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </section>
                </form>

                @if ($editing)
                    <div class="flex min-w-0 flex-col gap-4">
                        <section class="tk-card overflow-hidden">
                            <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Summary') }}</h2></div>
                            <div class="flex flex-col gap-4 px-5 pt-1 pb-5">
                                @php($low = $summary['stock'] <= $editing->low_stock_threshold)
                                <dl class="grid grid-cols-2 gap-3.5">
                                    <div>
                                        <dt class="text-[13px] font-semibold text-fg-muted">{{ __('Stock') }}</dt>
                                        <dd class="text-[22px] font-extrabold {{ $summary['stock'] <= 0 ? 'text-danger' : ($low ? 'text-warning' : '') }}">{{ angka($summary['stock']) }} {{ $baseName }}</dd>
                                        @if ($low)
                                            <dd><x-low-stock-badge :product="$editing" /></dd>
                                        @endif
                                    </div>
                                    <div>
                                        <dt class="text-[13px] font-semibold text-fg-muted">{{ __('Sold/week') }}</dt>
                                        <dd class="text-[22px] font-extrabold">{{ angka($summary['weekly']) }} {{ $baseName }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-[13px] font-semibold text-fg-muted">{{ __('Stock value') }}</dt>
                                        <dd class="text-[17px] font-bold">{{ rupiah($summary['value']) }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-[13px] font-semibold text-fg-muted">{{ __('Last received') }}</dt>
                                        <dd class="text-[17px] font-bold">{{ $summary['receivedAt'] ?? '—' }}</dd>
                                    </div>
                                </dl>
                                <a href="{{ route('stock.movements', ['product' => $editing->id]) }}" class="tk-btn tk-btn--secondary tk-btn--block"><x-icon.history class="ic-sm" />{{ __('See stock history') }}</a>
                            </div>
                        </section>

                        <section class="tk-card overflow-hidden">
                            <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Sell price history') }}</h2></div>
                            <ul class="flex flex-col px-5 pt-1 pb-5">
                                @foreach ($summary['prices'] as $change)
                                    <li wire:key="price-{{ $loop->index }}" class="flex justify-between gap-3 border-t border-line py-2.5 text-[15px]">
                                        <span>
                                            <b class="block font-semibold">{{ rupiah($change['price']) }}</b>
                                            <span class="text-[13px] text-fg-muted">{{ $change['date'] }}</span>
                                        </span>
                                        <span class="text-right text-fg-muted">
                                            @if ($change['previous'] === null)
                                                {{ __('First price') }}
                                            @elseif ($change['previous'] === $change['price'])
                                                {{ __('Grosir prices changed') }}
                                            @else
                                                {{ __('from :price', ['price' => rupiah($change['previous'])]) }}
                                            @endif
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    </div>
                @endif
            </div>

            @if ($editing && ! $inactive)
                <button type="button" wire:click="confirmRemove({{ $editing->id }})" class="tk-btn tk-btn--ghost text-danger lg:hidden">{{ $used ? __('Deactivate') : __('Delete') }}</button>
            @endif

            {{-- On phones the save button stays above the bottom menu. --}}
            <div class="sticky -bottom-4 z-10 -mx-4 mt-auto -mb-4 flex flex-wrap gap-2.5 border-t border-line bg-surface px-4 pt-3 pb-6 lg:hidden">
                <x-phone-form-errors />
                <button type="button" wire:click="cancel" class="tk-btn tk-btn--secondary">{{ __('Cancel') }}</button>
                <button type="submit" form="product-form" class="tk-btn tk-btn--primary flex-1">{{ __('Save') }}</button>
            </div>
        </div>
    @endif

    @if ($confirming)
        @if ($confirming->hasHistory())
            <x-confirm-sheet :title="__('Deactivate :name?', ['name' => $confirming->name])" :confirm="__('Deactivate')" :action="'remove('.$confirming->id.')'">
                {{ __('This product has sales or stock history, so it is kept. It cannot be sold until you activate it again.') }}
                @if ($showForm)
                    <p class="mt-2 font-semibold">{{ __('The form closes and changes you have not saved are lost.') }}</p>
                @endif
            </x-confirm-sheet>
        @else
            <x-confirm-sheet :title="__('Delete :name?', ['name' => $confirming->name])" :confirm="__('Delete')" :action="'remove('.$confirming->id.')'">
                {{ __('The product, its units and their price history are deleted. This cannot be undone.') }}
            </x-confirm-sheet>
        @endif
    @endif
</div>
