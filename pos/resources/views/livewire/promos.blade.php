<div class="flex flex-col gap-4">
    <x-page-head :title="__('Promos')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Add promo') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    @if (! $showForm)
        @error('promo')
            <p role="alert" class="flex items-start gap-2 rounded-md bg-danger-subtle p-3 text-body text-danger">
                <x-icon.circle-x class="mt-0.5 size-5 shrink-0" />{{ $message }}
            </p>
        @enderror
    @endif

    @if (session('belowCost'))
        <p role="status" class="flex items-start gap-2 rounded-md bg-warning-subtle p-3 text-body text-warning">
            <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />{{ session('belowCost') }}
        </p>
    @endif

    @if ($promos->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No promos yet.') }}</p>
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. --}}
        <table class="w-full bg-surface">
            <thead class="sr-only lg:not-sr-only">
                <tr class="bg-surface-muted text-left text-body-sm">
                    <th scope="col" class="h-11 px-4">{{ __('Name') }}</th>
                    <th scope="col" class="px-4">{{ __('Status') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Discount') }}</th>
                    <th scope="col" class="px-4">{{ __('Period') }}</th>
                    <th scope="col" class="px-4">{{ __('Covers') }}</th>
                    <th scope="col" class="px-4"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($promos as $promo)
                    @php($running = $promo->hasStarted() && ! $promo->hasEnded())
                    <tr wire:key="promo-{{ $promo->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 p-4 lg:table-row lg:p-0">
                        <td class="w-full text-label lg:h-11 lg:w-auto lg:px-4">{{ $promo->name }}</td>
                        <td class="lg:px-4">
                            {{-- Neutral badges: the word carries the state, not the colour. --}}
                            <span class="inline-flex items-center gap-1 rounded-sm bg-surface-muted px-2 py-0.5 text-body-sm text-fg">
                                @if ($running)
                                    <x-icon.tag class="size-4" />{{ __('Running') }}
                                @elseif ($promo->hasEnded())
                                    <x-icon.circle-check class="size-4" />{{ __('Ended') }}
                                @else
                                    <x-icon.clock class="size-4" />{{ __('Scheduled') }}
                                @endif
                            </span>
                        </td>
                        <td class="text-body-sm tabular-nums lg:px-4 lg:text-right">
                            {{ $promo->discount_type === 'percent' ? \App\Livewire\Settings::percent($promo->discount_value).'%' : __(':amount per base unit', ['amount' => rupiah($promo->discount_value)]) }}
                        </td>
                        <td class="w-full text-body-sm text-fg-muted tabular-nums lg:w-auto lg:px-4">
                            {{ waktu($promo->starts_at, $timeZone) }} – {{ waktu($promo->ends_at, $timeZone) }}
                        </td>
                        <td class="text-body-sm text-fg-muted tabular-nums lg:px-4">
                            {{ __(':products products, :categories categories', ['products' => $promo->products_count, 'categories' => $promo->categories_count]) }}
                        </td>
                        <td class="w-full lg:w-auto lg:px-4 lg:py-1">
                            <div class="flex flex-wrap gap-2 lg:justify-end">
                                @unless ($promo->hasEnded())
                                    <button type="button" wire:click="edit({{ $promo->id }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                        {{ __('Edit') }}
                                    </button>
                                @endunless
                                @if ($running)
                                    <button type="button" wire:click="confirmEnd({{ $promo->id }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                        {{ __('End now') }}
                                    </button>
                                @endif
                                @if ($promo->sale_items_exists)
                                    <span class="self-center text-body-sm text-fg-muted">{{ __('Has sales') }}</span>
                                @else
                                    <button type="button" wire:click="confirmDelete({{ $promo->id }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                        {{ __('Delete') }}
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($showForm)
        <div class="fixed inset-0 z-30 hidden bg-scrim lg:block"></div>
        <form wire:submit="save" role="dialog" aria-modal="true" aria-labelledby="promo-form-title"
            x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancel()"
            class="fixed inset-0 z-40 flex flex-col bg-surface lg:left-auto lg:w-120 lg:border-l lg:border-line-strong">
            <div class="flex h-14 shrink-0 items-center gap-2 border-b border-line px-2">
                <button type="button" wire:click="cancel" aria-label="{{ __('Back') }}" class="grid size-11 place-items-center rounded-md">
                    <x-icon.arrow-left class="size-6" />
                </button>
                <h2 id="promo-form-title" class="text-title">{{ $editingId ? __('Edit promo') : __('Add promo') }}</h2>
            </div>

            <div class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
                @error('promo')
                    <p role="alert" class="flex items-start gap-2 rounded-md bg-danger-subtle p-3 text-body text-danger">
                        <x-icon.circle-x class="mt-0.5 size-5 shrink-0" />{{ $message }}
                    </p>
                @enderror
                @if ($locked)
                    <p class="flex items-start gap-2 rounded-md bg-surface-muted p-3 text-body text-fg">
                        <x-icon.info class="mt-0.5 size-5 shrink-0" />{{ __('This promo has started, so only its end time can change.') }}
                    </p>
                @endif

                <x-field name="name" :label="__('Name')" wire:model="name" autocomplete="off" :disabled="$locked" class="disabled:bg-surface-muted disabled:text-fg-muted" />
                <x-select name="discount_type" :label="__('Discount type')" wire:model.live="discount_type" :disabled="$locked" class="disabled:bg-surface-muted disabled:text-fg-muted">
                    <option value="percent">{{ __('Percent') }}</option>
                    <option value="nominal">{{ __('Rupiah per base unit') }}</option>
                </x-select>
                <x-field name="discount_value" :money="$discount_type === 'nominal'" :label="$discount_type === 'percent' ? __('Discount (%)') : __('Discount per base unit')"
                    wire:model="discount_value" :inputmode="$discount_type === 'percent' ? 'decimal' : 'numeric'" autocomplete="off" :disabled="$locked" class="disabled:bg-surface-muted disabled:text-fg-muted" />
                <x-field name="starts_at" type="datetime-local" :label="__('Starts')" wire:model="starts_at" :disabled="$locked" class="tabular-nums disabled:bg-surface-muted disabled:text-fg-muted" />
                <x-field name="ends_at" type="datetime-local" :label="__('Ends')" wire:model="ends_at" class="tabular-nums" />
                <p class="-mt-2 text-body-sm text-fg-muted">{{ __('Times are in the shop time zone (:zone).', ['zone' => $timeZone]) }}</p>

                <fieldset @disabled($locked) class="flex flex-col gap-1">
                    <legend class="pb-1 text-label">{{ __('Categories') }}</legend>
                    <div class="max-h-60 divide-y divide-line overflow-y-auto rounded-md border border-line-strong">
                        @forelse ($categories as $category)
                            <label wire:key="category-{{ $category->id }}" class="flex min-h-11 items-center gap-3 px-3 text-body">
                                <input type="checkbox" value="{{ $category->id }}" wire:model="category_ids" class="size-5 shrink-0 accent-primary">{{ $category->name }}
                            </label>
                        @empty
                            <p class="p-3 text-body text-fg-muted">{{ __('No categories yet.') }}</p>
                        @endforelse
                    </div>
                </fieldset>

                <fieldset @disabled($locked) x-data="{ term: '' }" class="flex flex-col gap-1">
                    <legend class="pb-1 text-label">{{ __('Products') }}</legend>
                    <label for="promo-product-search" class="text-body-sm text-fg-muted">{{ __('Search products') }}</label>
                    <input id="promo-product-search" type="search" x-model="term" autocomplete="off"
                        class="h-12 w-full rounded-md border border-line-strong bg-surface px-3 text-body">
                    <div class="max-h-72 divide-y divide-line overflow-y-auto rounded-md border border-line-strong">
                        @forelse ($products as $product)
                            <label wire:key="product-{{ $product->id }}" data-name="{{ mb_strtolower($product->name) }}"
                                x-show="$el.dataset.name.includes(term.trim().toLowerCase())"
                                class="flex min-h-11 items-center gap-3 px-3 text-body">
                                <input type="checkbox" value="{{ $product->id }}" wire:model="product_ids" class="size-5 shrink-0 accent-primary">{{ $product->name }}
                            </label>
                        @empty
                            <p class="p-3 text-body text-fg-muted">{{ __('No products yet.') }}</p>
                        @endforelse
                        <p x-show="term.trim() !== '' && ! [...$root.querySelectorAll('[data-name]')].some(el => el.dataset.name.includes(term.trim().toLowerCase()))"
                            class="p-3 text-body text-fg-muted">{{ __('No product matches. Check the spelling, or choose a category.') }}</p>
                    </div>
                </fieldset>

                @error('coverage')
                    <p role="alert" class="flex items-start gap-1 text-body-sm text-danger">
                        <x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}
                    </p>
                @enderror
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
