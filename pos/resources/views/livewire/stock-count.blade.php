<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')" />

    @if ($result)
        <div role="status" class="flex flex-col gap-1 rounded-md bg-success-subtle p-3 text-body text-success">
            <p class="flex items-start gap-2"><x-icon.circle-check class="mt-0.5 size-5 shrink-0" />{{ __('Count finished. :count adjustments written.', ['count' => angka($result['adjusted'])]) }}</p>
            @foreach ($result['clamped'] as $row)
                <p class="pl-7 text-body-sm">{{ __(':name: wanted :wanted, stopped at :applied so stock stays at zero.', ['name' => $row['name'], 'wanted' => $row['wanted'], 'applied' => $row['applied']]) }}</p>
            @endforeach
        </div>
    @endif

    @if (! $count)
        <p class="text-body text-fg-muted">{{ __('Count the shelf, scan or type each product, then finish. The differences become stock adjustments.') }}</p>
        <form wire:submit="start" class="flex flex-col gap-4 lg:max-w-120">
            <x-select name="categoryId" :label="__('What to count')" wire:model="categoryId">
                <option value="">{{ __('Whole shop') }}</option>
                @foreach ($categories as $category)
                    <option value="{{ $category->id }}" wire:key="category-{{ $category->id }}">{{ $category->name }}</option>
                @endforeach
            </x-select>
            <button type="submit" class="inline-flex h-12 items-center justify-center gap-2 rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong">
                <x-icon.clipboard-list class="size-5" />{{ __('Start count') }}
            </button>
        </form>
    @else
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 class="text-title">{{ $count->category?->name ?? __('Whole shop') }}</h2>
                <p class="text-body-sm text-fg-muted tabular-nums">{{ __(':count products counted', ['count' => angka($lines->count())]) }}</p>
            </div>
            <button type="button" wire:click="confirmDiscard" class="inline-flex h-12 items-center text-label text-danger underline underline-offset-4">{{ __('Cancel count') }}</button>
        </div>

        <x-product-search />

        @error('quantity')
            <p role="alert" class="flex items-start gap-1 text-body-sm text-danger"><x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}</p>
        @enderror
        @error('count')
            <p role="alert" class="flex items-start gap-1 text-body-sm text-danger"><x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}</p>
        @enderror

        {{-- Scan-first list: the latest change is at the top. Search matches not counted yet come first, with an empty field. --}}
        <ul class="divide-y divide-line bg-surface">
            @foreach ($found as $product)
                <li wire:key="found-{{ $product->id }}" class="flex items-center justify-between gap-3 p-4">
                    <div class="min-w-0">
                        <p class="truncate text-label">{{ $product->name }}</p>
                        <p class="text-body-sm text-fg-muted tabular-nums">{{ __('Not counted yet') }} · {{ __('Recorded :count :unit', ['count' => angka($product->stock_on_hand), 'unit' => $product->units->first()->name]) }}</p>
                    </div>
                    <input type="text" inputmode="numeric" autocomplete="off" aria-label="{{ __('Counted quantity of :name', ['name' => $product->name]) }}" placeholder="0"
                        wire:change="setCount({{ $product->id }}, $event.target.value)"
                        class="h-12 w-24 shrink-0 rounded-md border border-line-strong bg-surface px-3 text-right text-money-md tabular-nums">
                </li>
            @endforeach
            @foreach ($lines as $line)
                @php($unitName = $line->product->units->first()->name)
                <li wire:key="line-{{ $line->id }}-{{ $line->counted_at->timestamp }}" class="flex items-center justify-between gap-3 p-4">
                    <div class="min-w-0">
                        <p class="truncate text-label">{{ $line->product->name }}</p>
                        <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-body-sm text-fg-muted tabular-nums">
                            {{ __('Recorded :count :unit', ['count' => angka($line->recorded_on_hand), 'unit' => $unitName]) }}
                            @if ($line->difference() !== 0)
                                <span class="inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-warning">
                                    <x-icon.triangle-alert class="size-4 shrink-0" />{{ __('Difference :count', ['count' => angka(abs($line->difference()))]) }}
                                </span>
                            @endif
                        </p>
                    </div>
                    <input type="text" inputmode="numeric" autocomplete="off" value="{{ $line->counted }}" aria-label="{{ __('Counted quantity of :name', ['name' => $line->product->name]) }}"
                        wire:change="setCount({{ $line->product_id }}, $event.target.value)"
                        class="h-12 w-24 shrink-0 rounded-md border border-line-strong bg-surface px-3 text-right text-money-md tabular-nums">
                </li>
            @endforeach
        </ul>
        @if ($lines->isEmpty() && $found->isEmpty())
            <p class="text-body text-fg-muted">{{ __('Scan a product to start counting.') }}</p>
        @endif

        <div class="sticky bottom-0 z-10 -mx-4 border-t border-line bg-surface p-4 lg:static lg:mx-0 lg:border-0 lg:bg-transparent lg:p-0">
            <button type="button" wire:click="confirmFinish" class="h-12 w-full rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong lg:max-w-120">{{ __('Finish count') }}</button>
        </div>
    @endif

    @if ($confirming === 'finish')
        <x-confirm-sheet :title="__('Finish count?')" :confirm="__('Finish count')" action="finish" :danger="false">
            @if ($summary->isEmpty())
                <p>{{ __('No differences. Nothing will be adjusted.') }}</p>
            @else
                <p>{{ __(':count products will be adjusted. Products not counted stay as they are.', ['count' => angka($summary->count())]) }}</p>
                <ul class="mt-2 flex flex-col gap-1 text-body-sm tabular-nums">
                    @foreach ($summary as $row)
                        <li>
                            {{ $row['name'] }}: {{ $row['applied'] > 0 ? '+' : '−' }}{{ angka(abs($row['applied'])) }}
                            @if ($row['applied'] !== $row['wanted'])
                                <span class="text-warning">· {{ __('stops at zero, wanted :wanted', ['wanted' => $row['wanted']]) }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="mt-2 text-body-sm text-fg-muted">{{ __('This cannot be undone.') }}</p>
        </x-confirm-sheet>
    @elseif ($confirming === 'discard')
        <x-confirm-sheet :title="__('Cancel this count?')" :confirm="__('Cancel count')" action="discard">
            {{ __('The counted numbers are dropped. Stock does not change.') }}
        </x-confirm-sheet>
    @endif
</div>
