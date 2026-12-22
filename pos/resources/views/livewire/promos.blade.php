{{-- Leaving the form puts focus back on the promo's row, or on the heading when there is none. --}}
<div class="flex flex-col gap-4" x-data x-on:promo-form-closed="$nextTick(() => {
        const row = $el.querySelector('[data-promo=&quot;' + $event.detail.id + '&quot;] button');
        const to = row ?? $el.querySelector('h1');
        if (! row) to.tabIndex = -1;
        to.focus();
    })">
    @php
        $zoneName = __(['Asia/Makassar' => 'WITA (Makassar)', 'Asia/Jayapura' => 'WIT (Jayapura)'][$timeZone] ?? 'WIB (Jakarta)');
        $percent = fn (int $bp) => str_replace(',0%', '%', \App\Support\MarginGuard::percent($bp));
    @endphp
    @if (! $showForm)
        <div wire:key="promo-list" class="flex flex-col gap-4">
            <x-page-head :title="__('Promos')" :sub="__('Times are in :zone. A promo item cannot get an item discount at the till.', ['zone' => $zoneName])">
                <x-slot:actions>
                    <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0">
                        <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Add promo') }}</span>
                    </button>
                </x-slot:actions>
            </x-page-head>
            <p class="text-body-sm text-fg-muted lg:hidden">{{ __('Times are in :zone. A promo item cannot get an item discount at the till.', ['zone' => $zoneName]) }}</p>

            @error('promo')
                <x-banner :tone="'danger'">{{ $message }}</x-banner>
            @enderror
            @if (session('belowCost'))
                <x-banner :tone="'warning'" role="status">{{ session('belowCost') }}</x-banner>
            @endif

            @if ($counts[''] === 0)
                <p class="text-body text-fg-muted">{{ __('No promos yet.') }}</p>
            @else
                <div class="tk-seg grid grid-cols-2 self-stretch sm:inline-flex sm:self-start" role="group" aria-label="{{ __('Filter') }}">
                    @foreach (['' => __('All'), 'running' => __('Running'), 'scheduled' => __('Scheduled'), 'ended' => __('Over')] as $key => $label)
                        <button type="button" wire:key="status-{{ $key }}" wire:click="$set('status', '{{ $key }}')" aria-pressed="{{ $status === $key ? 'true' : 'false' }}">{{ $label }} · {{ angka($counts[$key]) }}</button>
                    @endforeach
                </div>

                <section class="tk-card overflow-hidden">
                    <div class="tk-card__head"><h2 class="tk-card__title">{{ __(':count promos', ['count' => angka($promos->count())]) }}</h2></div>
                    @if ($promos->isEmpty())
                        <p class="px-5 pb-5 text-body text-fg-muted">{{ __('No promo with this status.') }}</p>
                    @else
                        {{-- Stacked rows on phones, a real table from 1024 px. --}}
                        <div class="relative overflow-x-auto">
                        <table class="tk-table max-lg:block">
                            <thead class="max-lg:hidden">
                                <tr>
                                    <th scope="col">{{ __('Name') }}</th>
                                    <th scope="col">{{ __('Covers') }}</th>
                                    <th scope="col" class="r">{{ __('Discount') }}</th>
                                    <th scope="col">{{ __('Period') }}</th>
                                    <th scope="col">{{ __('Status') }}</th>
                                    <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                                </tr>
                            </thead>
                            <tbody class="max-lg:block">
                                @foreach ($promos as $promo)
                                    @php
                                        $running = $promo->hasStarted() && ! $promo->hasEnded();
                                        $covers = array_filter([
                                            match ($promo->categories->count()) { 0 => null, 1 => __('Category :name', ['name' => $promo->categories->first()->name]), default => __(':count categories', ['count' => angka($promo->categories->count())]) },
                                            match ($promo->products->count()) { 0 => null, 1 => $promo->products->first()->name, default => __(':count products', ['count' => angka($promo->products->count())]) },
                                        ]);
                                    @endphp
                                    <tr wire:key="promo-{{ $promo->id }}" data-promo="{{ $promo->id }}" class="max-lg:flex max-lg:flex-wrap max-lg:items-center max-lg:gap-x-3 max-lg:gap-y-1 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-3 *:max-lg:border-0 *:max-lg:p-0">
                                        <td class="max-lg:min-w-0 max-lg:flex-1">
                                            <span class="block font-semibold">{{ $promo->name }}</span>
                                            @if ($promo->sale_items_exists)
                                                <span class="text-body-sm text-fg-muted">{{ __('Has sales') }}</span>
                                            @endif
                                        </td>
                                        <td class="max-lg:order-2 max-lg:basis-full max-lg:text-body-sm max-lg:text-fg-muted">{{ implode(', ', $covers) }}</td>
                                        <td class="r font-bold max-lg:order-3">
                                            {{ $promo->discount_type === 'percent' ? \App\Livewire\Settings::percent($promo->discount_value).'%' : __(':amount per base unit', ['amount' => rupiah($promo->discount_value)]) }}
                                        </td>
                                        <td class="max-lg:order-3 max-lg:text-body-sm max-lg:text-fg-muted">{{ waktu($promo->starts_at, $timeZone) }} – {{ waktu($promo->ends_at, $timeZone) }}</td>
                                        <td class="max-lg:order-1">
                                            @if ($running)
                                                <span class="tk-badge tk-badge--success"><x-icon.clock class="ic-xs" />{{ __('Running') }}</span>
                                            @elseif ($promo->hasEnded())
                                                <span class="text-fg-muted">{{ __('Over') }}</span>
                                            @else
                                                <span class="tk-badge tk-badge--neutral">{{ __('Scheduled') }}</span>
                                            @endif
                                        </td>
                                        <td class="max-lg:order-4 max-lg:basis-full">
                                            <div class="flex flex-wrap justify-end gap-1 lg:flex-nowrap">
                                                @unless ($promo->hasEnded())
                                                    <button type="button" wire:click="edit({{ $promo->id }})" aria-label="{{ __('Edit :name', ['name' => $promo->name]) }}"
                                                        class="tk-btn h-11 {{ $running ? 'tk-btn--ghost' : 'tk-btn--secondary' }}">{{ __('Edit') }}</button>
                                                @endunless
                                                @if ($running)
                                                    <button type="button" wire:click="confirmEnd({{ $promo->id }})" aria-label="{{ __('End now: :name', ['name' => $promo->name]) }}" class="tk-btn tk-btn--secondary h-11">{{ __('End now') }}</button>
                                                @endif
                                                {{-- PROMO-2: a promo with sales is ended, never deleted. --}}
                                                @unless ($promo->sale_items_exists)
                                                    <button type="button" wire:click="confirmDelete({{ $promo->id }})" aria-label="{{ __('Delete :name', ['name' => $promo->name]) }}"
                                                        class="tk-btn tk-btn--ghost h-11 text-danger">{{ __('Delete') }}</button>
                                                @endunless
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        </div>
                    @endif
                </section>
            @endif
        </div>
    @else
        @php
            $seg = fn (string $type) => $discount_type === $type ? 'true' : 'false';
            $chosen = $products->whereIn('id', $product_ids)->map(fn ($p) => ['product_ids', $p->id, $p->name])
                ->concat($categories->whereIn('id', $category_ids)->map(fn ($c) => ['category_ids', $c->id, __('Category :name', ['name' => $c->name])]));
            $disabled = 'disabled:bg-surface-muted disabled:text-fg-muted';
        @endphp
        {{-- A page of its own in place of the list: it starts at the top with focus on the heading. --}}
        <div wire:key="promo-form-page" class="flex flex-col gap-4 lg:gap-6"
            x-init="$el.closest('main').scrollTo(0, 0); $nextTick(() => $el.querySelector('h1').focus({ preventScroll: true }))">
            <x-page-head :title="$editingId ? __('Edit promo') : __('Add promo')" :sub="__('Times are in :zone. After the promo starts, only its end time can change.', ['zone' => $zoneName])"
                :back="route('promos')" :back-action="'cancel'" :back-label="__('Promos')">
                <x-slot:actions>
                    <button type="button" wire:click="cancel" class="tk-btn tk-btn--secondary max-lg:hidden">{{ __('Cancel') }}</button>
                    <button type="submit" form="promo-form" class="tk-btn tk-btn--primary max-lg:hidden">{{ __('Save promo') }}</button>
                </x-slot:actions>
            </x-page-head>

            @error('promo')
                <x-banner :tone="'danger'">{{ $message }}</x-banner>
            @enderror
            @if ($locked)
                <x-banner>{{ __('This promo has started, so only its end time can change.') }}</x-banner>
            @endif

            <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,3fr)_minmax(280px,2fr)]">
                <form id="promo-form" wire:submit="save" class="tk-card min-w-0">
                    <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Promo') }}</h2></div>
                    <div class="flex flex-col gap-4 px-5 pt-1 pb-5">
                        <x-field name="name" :label="__('Promo name')" wire:model="name" autocomplete="off" :disabled="$locked" :class="$disabled" />
                        <div class="tk-field">
                            <span id="discount-type-label" class="text-[15px] font-semibold">{{ __('Discount type') }}</span>
                            <div class="tk-seg self-start" role="group" aria-labelledby="discount-type-label">
                                <button type="button" wire:click="$set('discount_type', 'nominal')" aria-pressed="{{ $seg('nominal') }}" @disabled($locked)>{{ __('Rupiah per base unit') }}</button>
                                <button type="button" wire:click="$set('discount_type', 'percent')" aria-pressed="{{ $seg('percent') }}" @disabled($locked)>{{ __('Percent') }}</button>
                            </div>
                        </div>
                        <x-field name="discount_value" :money="$discount_type === 'nominal'" :label="$discount_type === 'percent' ? __('Discount (%)') : __('Discount per base unit')"
                            wire:model.live.debounce.400ms="discount_value" :inputmode="$discount_type === 'percent' ? 'decimal' : 'numeric'" autocomplete="off" :disabled="$locked" :class="$disabled" />
                        <div class="grid grid-cols-1 items-start gap-4 sm:grid-cols-2">
                            <x-field name="starts_at" type="datetime-local" :label="__('Starts')" wire:model="starts_at" :disabled="$locked" :class="'tabular-nums '.$disabled" />
                            <x-field name="ends_at" type="datetime-local" :label="__('Ends')" wire:model="ends_at" class="tabular-nums" />
                        </div>
                        <p class="-mt-2 text-body-sm text-fg-muted">{{ __('Times are in :zone.', ['zone' => $zoneName]) }}</p>

                        {{-- A constant x-data: Alpine starts over, losing the tab and the search, when its text changes on a reply. --}}
                        <div x-data="{ scope: 'product', term: '' }" x-init="if (! $wire.product_ids.length && $wire.category_ids.length) scope = 'category'" class="tk-field" data-covers>
                            <span id="covers-label" class="text-[15px] font-semibold">{{ __('Covers') }}</span>
                            <div class="tk-seg self-start" role="group" aria-labelledby="covers-label">
                                <button type="button" x-on:click="scope = 'product'" :aria-pressed="(scope === 'product').toString()">{{ __('Product') }}</button>
                                <button type="button" x-on:click="scope = 'category'" :aria-pressed="(scope === 'category').toString()">{{ __('Category') }}</button>
                            </div>

                            @if ($chosen->isNotEmpty())
                                <ul class="mt-1.5 flex flex-wrap gap-2">
                                    @foreach ($chosen as [$field, $id, $label])
                                        <li wire:key="chosen-{{ $field }}-{{ $id }}" class="tk-badge tk-badge--neutral h-auto min-h-11 gap-1 whitespace-normal {{ $locked ? '' : 'pr-0' }} text-body-sm">
                                            {{ $label }}
                                            @unless ($locked)
                                                <button type="button" x-on:click="$el.closest('[data-covers]').querySelector('[aria-labelledby=covers-label] [aria-pressed=true]').focus(); $wire.$set('{{ $field }}', $wire.{{ $field }}.filter(i => i != {{ $id }}))"
                                                    aria-label="{{ __('Remove :name', ['name' => $label]) }}" class="grid size-11 shrink-0 place-items-center rounded-sm">
                                                    <x-icon.x class="ic-xs" />
                                                </button>
                                            @endunless
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            <fieldset @disabled($locked) x-show="scope === 'product'" class="flex min-w-0 flex-col gap-1">
                                <legend class="sr-only">{{ __('Products') }}</legend>
                                <label class="tk-search">
                                    <x-icon.search class="ic-sm pointer-events-none" />
                                    <input type="search" x-model="term" x-on:keydown.enter.prevent autocomplete="off" aria-label="{{ __('Search products') }}" placeholder="{{ __('Search products') }}">
                                </label>
                                <div class="max-h-72 divide-y divide-line overflow-y-auto rounded-md border border-line-strong">
                                    @forelse ($products as $product)
                                        <label wire:key="product-{{ $product->id }}" data-name="{{ mb_strtolower($product->name) }}"
                                            x-show="$el.dataset.name.includes(term.trim().toLowerCase())"
                                            class="flex min-h-11 items-center gap-3 px-3 text-body">
                                            <input type="checkbox" value="{{ $product->id }}" wire:model.live="product_ids" class="size-5 shrink-0 accent-primary">{{ $product->name }}
                                        </label>
                                    @empty
                                        <p class="p-3 text-body text-fg-muted">{{ __('No products yet.') }}</p>
                                    @endforelse
                                    <p x-show="term.trim() !== '' && ! [...$root.querySelectorAll('[data-name]')].some(el => el.dataset.name.includes(term.trim().toLowerCase()))"
                                        class="p-3 text-body text-fg-muted">{{ __('No product matches. Check the spelling, or choose a category.') }}</p>
                                </div>
                            </fieldset>

                            <fieldset @disabled($locked) x-show="scope === 'category'" class="min-w-0">
                                <legend class="sr-only">{{ __('Categories') }}</legend>
                                <div class="max-h-72 divide-y divide-line overflow-y-auto rounded-md border border-line-strong">
                                    @forelse ($categories as $category)
                                        <label wire:key="category-{{ $category->id }}" class="flex min-h-11 items-center gap-3 px-3 text-body">
                                            <input type="checkbox" value="{{ $category->id }}" wire:model.live="category_ids" class="size-5 shrink-0 accent-primary">{{ $category->name }}
                                        </label>
                                    @empty
                                        <p class="p-3 text-body text-fg-muted">{{ __('No categories yet.') }}</p>
                                    @endforelse
                                </div>
                            </fieldset>

                            @error('coverage')
                                <p role="alert" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </form>

                <section class="tk-card min-w-0" aria-labelledby="preview-title">
                    <div class="tk-card__head"><h2 id="preview-title" class="tk-card__title">{{ __('Price preview') }}</h2></div>
                    <div class="flex flex-col gap-4 px-5 pt-1 pb-5">
                        @if (! $preview || $preview['total'] === 0)
                            <p class="text-body text-fg-muted">{{ __('Fill in the discount and choose what it covers to see the new prices.') }}</p>
                        @else
                            <ul>
                                @foreach ($preview['rows'] as $row)
                                    <li wire:key="preview-{{ $loop->index }}" class="flex justify-between gap-3 border-t border-line py-2.5">
                                        <span class="min-w-0">
                                            <b class="block font-semibold">{{ $row['name'] }}</b>
                                            <span class="text-body-sm text-fg-muted">{{ __('margin :before → :after', [
                                                'before' => $row['marginBefore'] === null ? '—' : \App\Support\MarginGuard::percent($row['marginBefore']),
                                                'after' => $row['marginAfter'] === null ? '—' : \App\Support\MarginGuard::percent($row['marginAfter']),
                                            ]) }}</span>
                                        </span>
                                        <span class="shrink-0 text-right">
                                            <span class="sr-only">{{ __('Normal price') }}</span>
                                            <s class="text-body-sm text-fg-muted">{{ rupiah($row['before']) }}</s><br>
                                            <span class="sr-only">{{ __('Promo price') }}</span>
                                            <b>{{ rupiah($row['after']) }}</b>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                            @if ($preview['total'] > count($preview['rows']))
                                <p class="text-body-sm text-fg-muted">{{ __('And :count more products.', ['count' => angka($preview['total'] - count($preview['rows']))]) }}</p>
                            @endif
                            @php($names = fn (array $all) => implode(', ', array_slice($all, 0, 10)).(count($all) > 10 ? ', …' : ''))
                            @if ($preview['belowCost'])
                                <x-banner :tone="'warning'">{{ __('The promo price is below cost for: :products.', ['products' => $names($preview['belowCost'])]) }}</x-banner>
                            @endif
                            @if ($preview['belowMargin'])
                                <x-banner :tone="'warning'">{{ __('The margin is below the minimum of :percent for: :products.', ['percent' => $percent($minimum), 'products' => $names($preview['belowMargin'])]) }}</x-banner>
                            @endif
                            @if (! $preview['belowCost'] && ! $preview['belowMargin'])
                                <x-banner :tone="'success'">{{ __('All products are still above the minimum margin of :percent.', ['percent' => $percent($minimum)]) }}</x-banner>
                            @endif
                        @endif
                    </div>
                </section>
            </div>

            {{-- On phones the save button stays above the bottom menu. --}}
            <div class="sticky -bottom-4 z-10 -mx-4 mt-auto -mb-4 flex flex-wrap gap-2.5 border-t border-line bg-surface px-4 pt-3 pb-6 lg:hidden">
                <x-phone-form-errors />
                <button type="button" wire:click="cancel" class="tk-btn tk-btn--secondary">{{ __('Cancel') }}</button>
                <button type="submit" form="promo-form" class="tk-btn tk-btn--primary flex-1">{{ __('Save promo') }}</button>
            </div>
        </div>
    @endif

    @if ($confirming)
        <x-confirm-sheet :title="__('Delete :name?', ['name' => $confirming->name])" :confirm="__('Delete')" :action="'delete('.$confirming->id.')'">
            {{ __('This cannot be undone.') }}
        </x-confirm-sheet>
    @endif

    @if ($ending)
        <x-confirm-sheet :title="__('End :name now?', ['name' => $ending->name])" :confirm="__('End now')" :action="'end('.$ending->id.')'">
            {{ __('New sales go back to normal prices.') }}
        </x-confirm-sheet>
    @endif
</div>
