@php($ready = $suppliers->where('count', '>', 0)->count())
<div class="flex flex-col gap-6">
    <x-page-head :title="__('Restock')" :sub="$updated ? __('Updated :at', ['at' => $updated]) : __('Never updated')">
        <x-slot:actions>
            <button type="button" wire:click="refreshForecasts" wire:loading.attr="disabled" @disabled($busy) class="tk-btn tk-btn--secondary max-lg:size-11 max-lg:px-0">
                <x-icon.refresh-cw wire:loading.class="motion-safe:animate-spin" wire:target="refreshForecasts" class="ic-sm" />
                <span class="max-lg:sr-only">
                    <span wire:loading.remove wire:target="refreshForecasts">{{ __('Refresh') }}</span>
                    <span wire:loading wire:target="refreshForecasts">{{ __('Refreshing…') }}</span>
                </span>
            </button>
            @if ($ready > 1)
                <button type="button" wire:click="createOrders" wire:loading.attr="disabled" class="tk-btn tk-btn--primary max-lg:px-3">{{ __('Create all orders') }}</button>
            @endif
        </x-slot:actions>
    </x-page-head>
    <p class="-mb-3 text-body-sm text-fg-muted lg:hidden">{{ $updated ? __('Updated :at', ['at' => $updated]) : __('Never updated') }}</p>

    {{-- Notices slot: what needs action (Task 33: open stock gaps). Empty when nothing does; no "all good" banner. --}}
    <section id="notices" aria-label="{{ __('Needs attention') }}" class="flex flex-col gap-2 empty:hidden">@foreach ($notices as $notice)
        <x-banner wire:key="notice-{{ $loop->index }}" :tone="$notice['tone']">
            {{ $notice['text'] }} <a href="{{ $notice['href'] }}" class="-my-3 inline-block px-2 py-3 font-semibold underline underline-offset-4">{{ $notice['action'] }}</a>
        </x-banner>
    @endforeach</section>

    @if ($busy)
        {{-- Polls only while a refresh is queued or running; the job never runs in this request. --}}
        <div wire:poll.10s><x-banner role="status">{{ __('The refresh has started in the background. This page loads the results when it finishes.') }}</x-banner></div>
    @endif

    @if ($failed)
        <x-banner :tone="'warning'">{{ $hasRun ? __('The last refresh failed (:at). These are the last results that succeeded.', ['at' => $failed]) : __('The last refresh failed (:at). Try Refresh again later.', ['at' => $failed]) }}</x-banner>
    @endif

    @error('packs')
        <x-banner :tone="'danger'">{{ $message }}</x-banner>
    @enderror

    @if (! $hasRun)
        <p class="text-body text-fg-muted">{{ __('No restock advice yet. Press Refresh to work out the first one.') }}</p>
    @else
        <section aria-labelledby="order-title" class="flex flex-col gap-4">
            <h2 id="order-title" class="sr-only">{{ __('To order (:count)', ['count' => $toOrder->count()]) }}</h2>
            @if ($toOrder->isEmpty())
                <p class="text-body text-fg-muted">{{ __('Nothing needs ordering right now.') }}</p>
            @else
                <div class="grid gap-4 lg:grid-cols-3">
                    <x-stat :label="__('Estimated cost')" :value="rupiah($suppliers->sum('cost'))">{{ __(':count products with a supplier', ['count' => angka($suppliers->sum('count'))]) }}</x-stat>
                    <x-stat :label="__('Runs out within 2 days')" :value="__(':count products', ['count' => angka($soon)])" class="*:[dd]:first-of-type:text-danger">
                        @if ($out->isNotEmpty())
                            {{ $out->count() === 1 ? __('including :name, already out', ['name' => $out->first()]) : __('including :count already out', ['count' => angka($out->count())]) }}
                        @endif
                    </x-stat>
                    <x-stat :label="__('Without a supplier')" :value="__(':count products', ['count' => angka($orphans->count())])">
                        @if ($orphans->isNotEmpty())
                            <a href="#no-supplier" class="inline-flex min-h-11 items-center font-semibold text-primary">{{ __('Choose a supplier') }}</a>
                        @endif
                    </x-stat>
                </div>

                @foreach ($suppliers as $supplier)
                    <section wire:key="supplier-{{ $supplier['id'] }}" aria-labelledby="supplier-{{ $supplier['id'] }}" class="tk-card overflow-hidden">
                        <div class="flex flex-wrap items-center gap-3 px-5 py-4">
                            <span class="tk-attn__icon tk-attn__icon--primary"><x-icon.truck class="ic-sm" /></span>
                            <div class="min-w-50 flex-1">
                                <h3 id="supplier-{{ $supplier['id'] }}" class="tk-card__title">{{ $supplier['name'] }}</h3>
                                <p class="text-body-sm text-fg-muted">
                                    {{ $supplier['whatsapp'] ? __('WA :number', ['number' => $supplier['whatsapp']]) : __('No WhatsApp number') }}
                                    · {{ $supplier['leadTime'] === null ? __('Lead time not set') : __('usually delivers in :days days', ['days' => $supplier['leadTime']]) }}
                                </p>
                            </div>
                            <div class="mr-2 text-right max-lg:mr-0 max-lg:flex max-lg:w-full max-lg:items-baseline max-lg:justify-between">
                                <p class="text-caption font-semibold text-fg-muted">{{ __(':count products', ['count' => angka($supplier['count'])]) }}</p>
                                <p class="text-money-md">{{ rupiah($supplier['cost']) }}</p>
                            </div>
                            <button type="button" wire:click="createOrders({{ $supplier['id'] }})" wire:loading.attr="disabled" @disabled($supplier['count'] === 0)
                                class="tk-btn {{ $ready > 1 ? 'tk-btn--secondary' : 'tk-btn--primary' }} max-lg:w-full">{{ __('Create order') }}</button>
                        </div>
                        @include('partials.restock-supplier', ['rows' => $supplier['rows']])
                    </section>
                @endforeach

                @if ($orphans->isNotEmpty())
                    <section id="no-supplier" aria-labelledby="no-supplier-title" class="tk-card overflow-hidden">
                        <div class="tk-card__head"><h3 id="no-supplier-title" class="tk-card__title">{{ __('No supplier yet') }}</h3></div>
                        @include('partials.restock-supplier', ['rows' => $orphans])
                    </section>
                @endif
            @endif
        </section>

        @if ($notPossible->isNotEmpty())
            <section aria-labelledby="impossible-title" class="tk-card overflow-hidden">
                <div class="tk-card__head"><h2 id="impossible-title" class="tk-card__title">{{ __('Cannot be worked out yet (:count)', ['count' => $notPossible->count()]) }}</h2></div>
                @include('partials.restock-rows', ['rows' => $notPossible])
            </section>
        @endif

        @if ($notNeeded->isNotEmpty())
            <details class="tk-card overflow-hidden">
                <summary class="flex min-h-12 cursor-pointer items-center px-5 font-semibold text-primary">{{ __('No order needed (:count)', ['count' => $notNeeded->count()]) }}</summary>
                @include('partials.restock-rows', ['rows' => $notNeeded])
            </details>
        @endif
    @endif

    {{-- MRG-2: shown whether or not a forecast exists; it does not depend on one. --}}
    <section id="slow" aria-labelledby="slow-title" class="flex flex-col gap-3">
        <div>
            <h2 id="slow-title" class="text-title">{{ __('Slow movers (:count)', ['count' => $slowMovers->count()]) }}</h2>
            <p class="text-body-sm text-fg-muted">{{ __('In stock, no sale in the last 30 days. Biggest stock value at cost first.') }}</p>
        </div>
        @forelse ($slowMovers as $product)
            <div wire:key="slow-{{ $product->id }}" class="flex items-baseline justify-between gap-3 border-b border-line py-2">
                <div>
                    <p class="text-label">{{ $product->name }}</p>
                    <p class="text-body-sm text-fg-muted tabular-nums">{{ __(':count in stock (base units)', ['count' => angka($product->stock_on_hand)]) }}</p>
                </div>
                <p class="text-money-sm tabular-nums">{{ rupiah($product->stock_on_hand * $product->cost_price) }}</p>
            </div>
        @empty
            <p class="text-body text-fg-muted">{{ __('No slow movers right now.') }}</p>
        @endforelse
    </section>
</div>
