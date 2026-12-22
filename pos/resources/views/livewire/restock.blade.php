<div class="flex flex-col gap-6 lg:gap-8">
    <x-page-head :title="__('Restock')" />

    {{-- Notices slot: what needs action (Task 33: open stock gaps). Empty when nothing does; no "all good" banner. --}}
    <section id="notices" aria-label="{{ __('Needs attention') }}" class="flex flex-col gap-2 empty:hidden">@foreach ($notices as $notice)
        <div wire:key="notice-{{ $loop->index }}"
            class="flex items-start gap-2 rounded-md p-3 text-body {{ $notice['tone'] === 'danger' ? 'bg-danger-subtle text-danger' : 'bg-warning-subtle text-warning' }}">
            @if ($notice['tone'] === 'danger')
                <x-icon.circle-x class="mt-0.5 size-5 shrink-0" />
            @else
                <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />
            @endif
            <p class="flex-1">{{ $notice['text'] }}</p>
            <a href="{{ $notice['href'] }}" class="text-label underline underline-offset-4">{{ $notice['action'] }}</a>
        </div>
    @endforeach</section>

    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-body-sm text-fg-muted">{{ $updated ? __('Updated :at', ['at' => $updated]) : __('Never updated') }}</p>
            <button type="button" wire:click="refreshForecasts" wire:loading.attr="disabled" @disabled($busy)
                class="inline-flex h-12 items-center gap-2 rounded-md border border-line-strong px-4 text-label focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary {{ $busy ? 'bg-surface-muted text-fg-muted' : 'bg-surface text-fg active:bg-surface-muted' }}">
                <x-icon.refresh-cw wire:loading.class="motion-safe:animate-spin" wire:target="refreshForecasts" class="size-5" />
                <span wire:loading.remove wire:target="refreshForecasts">{{ __('Refresh') }}</span>
                <span wire:loading wire:target="refreshForecasts">{{ __('Refreshing…') }}</span>
            </button>
        </div>

        @if ($busy)
            {{-- Polls only while a refresh is queued or running; the job never runs in this request. --}}
            <p wire:poll.10s role="status" class="flex items-start gap-2 rounded-md bg-surface-muted p-3 text-body text-fg">
                <x-icon.info class="mt-0.5 size-5 shrink-0" />{{ __('The refresh has started in the background. This page loads the results when it finishes.') }}
            </p>
        @endif

        @if ($failed && $hasRun)
            <p class="flex items-start gap-2 rounded-md bg-warning-subtle p-3 text-body text-warning">
                <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />{{ __('The last refresh failed (:at). These are the last results that succeeded.', ['at' => $failed]) }}
            </p>
        @elseif ($failed)
            <p class="flex items-start gap-2 rounded-md bg-warning-subtle p-3 text-body text-warning">
                <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />{{ __('The last refresh failed (:at). Try Refresh again later.', ['at' => $failed]) }}
            </p>
        @endif
    </div>

    @if (! $hasRun)
        <p class="text-body text-fg-muted">{{ __('No restock advice yet. Press Refresh to work out the first one.') }}</p>
    @else
        <section aria-labelledby="order-title" class="flex flex-col gap-3">
            <h2 id="order-title" class="text-title">{{ __('To order (:count)', ['count' => $toOrder->count()]) }}</h2>
            @if ($toOrder->isEmpty())
                <p class="text-body text-fg-muted">{{ __('Nothing needs ordering right now.') }}</p>
            @else
                @include('partials.restock-rows', ['rows' => $toOrder, 'selectable' => true])
                @error('selected')
                    <p class="flex items-start gap-1 text-body-sm text-danger"><x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}</p>
                @enderror
                <button type="button" wire:click="createOrders" wire:loading.attr="disabled" @disabled($selected === [])
                    class="h-12 self-start rounded-md px-4 text-label focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary {{ $selected === [] ? 'bg-surface-muted text-fg-muted' : 'bg-primary text-on-primary active:bg-primary-strong' }}">{{ __('Create order') }}</button>
            @endif
        </section>

        @if ($notPossible->isNotEmpty())
            <section aria-labelledby="impossible-title" class="flex flex-col gap-3">
                <h2 id="impossible-title" class="text-title">{{ __('Cannot be worked out yet (:count)', ['count' => $notPossible->count()]) }}</h2>
                @include('partials.restock-rows', ['rows' => $notPossible])
            </section>
        @endif

        @if ($notNeeded->isNotEmpty())
            <details>
                <summary class="flex h-12 cursor-pointer items-center text-label text-primary">{{ __('No order needed (:count)', ['count' => $notNeeded->count()]) }}</summary>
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
