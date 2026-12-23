<div class="flex flex-col gap-4">
    <x-page-head :title="$count ? __('Stock count') : __('Stock')">
        @if ($count)
            <x-slot:actions>
                <button type="button" wire:click="confirmDiscard" class="tk-btn tk-btn--ghost text-danger">{{ __('Abandon') }}</button>
            </x-slot:actions>
        @endif
    </x-page-head>

    @if ($result)
        <x-banner :tone="'success'" role="status">
            <p>{{ __('Count finished. :count adjustments written.', ['count' => angka($result['adjusted'])]) }}</p>
            @foreach ($result['clamped'] as $row)
                <p class="text-body-sm">{{ __(':name: wanted :wanted, stopped at :applied so stock stays at zero.', ['name' => $row['name'], 'wanted' => $row['wanted'], 'applied' => $row['applied']]) }}</p>
            @endforeach
        </x-banner>
    @endif

    @if (! $count)
        <form wire:submit="start" class="tk-card flex flex-col gap-4 p-5 lg:max-w-120">
            <p class="text-body text-fg-muted">{{ __('Count the shelf, scan or type each product, then finish. The differences become stock adjustments.') }}</p>
            <x-select name="categoryId" :label="__('What to count')" wire:model="categoryId">
                <option value="">{{ __('Whole shop') }}</option>
                @foreach ($categories as $category)
                    <option value="{{ $category->id }}" wire:key="category-{{ $category->id }}">{{ $category->name }}</option>
                @endforeach
            </x-select>
            <button type="submit" class="tk-btn tk-btn--primary tk-btn--lg">
                <x-icon.clipboard-list class="ic-sm" />{{ __('Start count') }}
            </button>
        </form>
    @else
        @php($shownId = $lines->contains('product_id', (int) (is_scalar($current) ? $current : 0)) ? (int) $current : $lines->first()?->product_id)
        <div class="flex w-full max-w-180 flex-col">
            <div class="flex flex-col gap-2.5 rounded-t-lg border border-line bg-surface px-4 py-3.5">
                <div class="flex justify-between gap-3 text-[15px]">
                    <span><span class="text-fg-muted">{{ __('Counting:') }}</span> <b>{{ $count->category?->name ?? __('Whole shop') }}</b></span>
                    <span class="text-right">{{ __(':count of :total products', ['count' => angka($lines->count()), 'total' => angka($total)]) }}</span>
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-surface-muted" aria-hidden="true">
                    <div class="h-full rounded-full bg-primary" style="width: {{ $total ? intdiv($lines->count() * 100, $total) : 0 }}%"></div>
                </div>
                <x-product-search :capped="$capped" :placeholder="__('Scan or type a product')" />
                @foreach (['quantity', 'count'] as $field)
                    @error($field)
                        <p role="alert" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                    @enderror
                @endforeach
            </div>

            {{-- The line counted last is on top; one line at a time has the stepper. A search narrows what is not counted yet. --}}
            <ul class="border-x border-line bg-surface">
                @foreach ($lines as $line)
                    @php($unitName = $line->product->units->first()->name)
                    @php($difference = $line->difference())
                    @php($recorded = __('Recorded :count :unit', ['count' => angka($line->recorded_on_hand), 'unit' => $unitName]))
                    <li wire:key="line-{{ $line->id }}" class="border-b border-line">
                        @if ($line->product_id === $shownId)
                            <div class="flex flex-col gap-2.5 bg-primary-subtle px-4 py-3.5">
                                <div class="flex items-center justify-between gap-3">
                                    <b class="min-w-0">{{ $line->product->name }}</b>
                                    @include('livewire.partials.count-badge')
                                </div>
                                <div class="flex flex-wrap items-center justify-between gap-3">
                                    <span class="text-body-sm text-primary-strong">{{ $recorded }}</span>
                                    <div class="tk-stepper">
                                        <button type="button" wire:click="step({{ $line->product_id }}, -1)" aria-label="{{ __('Decrease quantity of :name', ['name' => $line->product->name]) }}" {{ $line->counted ? '' : 'disabled' }}>
                                            <x-icon.minus class="ic-sm" />
                                        </button>
                                        <input type="text" inputmode="numeric" autocomplete="off" value="{{ $line->counted }}" wire:key="counted-{{ $line->id }}-{{ $line->counted }}"
                                            aria-label="{{ __('Counted quantity of :name', ['name' => $line->product->name]) }}"
                                            wire:change="setCount({{ $line->product_id }}, $event.target.value)"
                                            class="h-full w-20 text-center text-money-md">
                                        <button type="button" wire:click="step({{ $line->product_id }}, 1)" aria-label="{{ __('Increase quantity of :name', ['name' => $line->product->name]) }}">
                                            <x-icon.plus class="ic-sm" />
                                        </button>
                                    </div>
                                </div>
                            </div>
                        @else
                            <button type="button" wire:click="$set('current', {{ $line->product_id }})" class="flex w-full items-center gap-3 px-4 py-3 text-left">
                                <span class="min-w-0 flex-1">
                                    <b class="block font-semibold">{{ $line->product->name }}</b>
                                    <span class="text-body-sm text-fg-muted">{{ $recorded }} · {{ __('counted :count', ['count' => angka($line->counted)]) }}</span>
                                </span>
                                @include('livewire.partials.count-badge')
                            </button>
                        @endif
                    </li>
                @endforeach
                @foreach ($found as $product)
                    <li wire:key="found-{{ $product->id }}" class="flex items-center gap-3 border-b border-line px-4 py-3">
                        <div class="min-w-0 flex-1">
                            <p class="font-semibold text-fg-muted">{{ $product->name }}</p>
                            <p class="text-body-sm text-fg-muted">{{ __('Not counted yet') }} · {{ __('Recorded :count :unit', ['count' => angka($product->stock_on_hand), 'unit' => $product->units->first()->name]) }}</p>
                        </div>
                        <input type="text" inputmode="numeric" autocomplete="off" aria-label="{{ __('Counted quantity of :name', ['name' => $product->name]) }}" placeholder="0"
                            wire:change="setCount({{ $product->id }}, $event.target.value)"
                            class="tk-input w-24 shrink-0 text-right placeholder:text-fg-muted">
                    </li>
                @endforeach
            </ul>

            {{-- -bottom-4 cancels the page's own padding, so the bar sits on the bottom menu. --}}
            <div class="sticky -bottom-4 z-10 rounded-b-lg border border-line bg-surface px-4 pt-3 pb-6 lg:static lg:pb-3.5">
                <button type="button" wire:click="confirmFinish" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block">
                    {{ $differences ? __('Finish count · :count differences', ['count' => angka($differences)]) : __('Finish count') }}
                </button>
            </div>
        </div>
    @endif

    @if ($confirming === 'finish')
        <x-confirm-sheet :title="__('Finish count?')" :confirm="$summary->isEmpty() ? __('Finish count') : __('Save :count adjustments', ['count' => angka($summary->count())])" action="finish" :danger="false">
            @if ($summary->isEmpty())
                <p>{{ __('No differences. Nothing will be adjusted.') }}</p>
            @else
                <p class="text-fg-muted">{{ __(':count products will be adjusted. :rest products not counted stay as they are.', ['count' => angka($summary->count()), 'rest' => angka($total - $lines->count())]) }}</p>
                <ul class="mt-2.5">
                    @foreach ($summary as $row)
                        <li wire:key="summary-{{ $loop->index }}" class="flex justify-between gap-3 border-t border-line py-2.5 text-[15px]">
                            <span class="min-w-0">
                                {{ $row['name'] }}
                                @if ($row['applied'] !== $row['wanted'])
                                    <span class="block text-body-sm text-warning">{{ __('stops at zero, wanted :wanted', ['wanted' => $row['wanted']]) }}</span>
                                @endif
                            </span>
                            <b class="{{ $row['applied'] > 0 ? 'text-success' : 'text-danger' }}">{{ $row['applied'] > 0 ? '+' : '−' }}{{ angka(abs($row['applied'])) }}</b>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="my-2 text-body-sm text-fg-muted">{{ __('This cannot be undone.') }}</p>
        </x-confirm-sheet>
    @elseif ($confirming === 'discard')
        <x-confirm-sheet :title="__('Cancel this count?')" :confirm="__('Cancel count')" action="discard">
            {{ __('The counted numbers are dropped. Stock does not change.') }}
        </x-confirm-sheet>
    @endif
</div>
