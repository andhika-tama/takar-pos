<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')" />

    <x-product-search :capped="$capped" />

    <x-select name="product_id" :label="__('Product')" wire:model.live="product_id">
        <option value="">{{ __('Choose a product') }}</option>
        @foreach ($products as $option)
            <option value="{{ $option->id }}" wire:key="product-option-{{ $option->id }}">{{ $option->name }}</option>
        @endforeach
    </x-select>

    @if (! $product)
        <p class="text-body text-fg-muted">{{ __('Choose a product to see its stock history.') }}</p>
    @else
        @php($unitName = $product->units->first()->name)
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg bg-surface p-4">
            <p class="text-body-sm text-fg-muted">{{ __('On hand') }}</p>
            <p class="text-title tabular-nums">{{ angka($product->stock_on_hand) }} {{ $unitName }}</p>
            <x-low-stock-badge :product="$product" />
        </div>

        @if ($movements->isEmpty())
            <p class="text-body text-fg-muted">{{ __('No stock movements yet.') }}</p>
        @else
            {{-- Stacked rows on phones, a real table from 1024 px. --}}
            <table class="w-full bg-surface">
                <thead class="sr-only lg:not-sr-only">
                    <tr class="bg-surface-muted text-left text-body-sm">
                        <th scope="col" class="h-11 px-4">{{ __('Type') }}</th>
                        <th scope="col" class="px-4">{{ __('When') }}</th>
                        <th scope="col" class="px-4">{{ __('Reason') }}</th>
                        <th scope="col" class="px-4">{{ __('By') }}</th>
                        <th scope="col" class="px-4 text-right">{{ __('Change, in :unit', ['unit' => $unitName]) }}</th>
                        <th scope="col" class="px-4 text-right">{{ __('On hand after') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($movements as $movement)
                        <tr wire:key="movement-{{ $movement->id }}" class="grid grid-cols-2 gap-x-3 gap-y-1 p-4 lg:table-row lg:p-0">
                            <td class="text-label lg:h-11 lg:px-4 lg:text-body">{{ $movement->typeLabel() }}</td>
                            <td class="row-span-2 text-right text-label tabular-nums lg:hidden">
                                {{ $movement->quantity > 0 ? '+' : '−' }}{{ angka(abs($movement->quantity)) }}
                                <span class="block text-body-sm text-fg-muted">{{ __('After: :count', ['count' => angka($movement->stock_after)]) }}</span>
                            </td>
                            <td class="text-body-sm text-fg-muted lg:px-4 lg:text-body lg:text-fg">{{ waktu($movement->created_at, $timeZone) }}</td>
                            <td class="col-span-2 text-body-sm lg:px-4 lg:text-body">{{ $movement->reason }}</td>
                            <td class="col-span-2 text-body-sm text-fg-muted lg:px-4 lg:text-body lg:text-fg">{{ $movement->user->name }}</td>
                            <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ $movement->quantity > 0 ? '+' : '−' }}{{ angka(abs($movement->quantity)) }}</td>
                            <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ angka($movement->stock_after) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            {{ $movements->links('partials.pagination') }}
        @endif
    @endif
</div>
