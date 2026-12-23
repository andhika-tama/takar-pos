<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')" />

    <x-product-search :capped="$capped" />

    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
        <div class="sm:w-85">
            <x-select name="product_id" :label="__('Product')" wire:model.live="product_id">
                <option value="">{{ __('Choose a product') }}</option>
                @foreach ($products as $option)
                    <option value="{{ $option->id }}" wire:key="product-option-{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </x-select>
        </div>
        <div class="sm:w-50">
            <x-select name="type" :label="__('Type')" wire:model.live="type">
                <option value="">{{ __('All types') }}</option>
                @foreach (\App\Livewire\Stock\Movements::TYPES as $value)
                    <option value="{{ $value }}">{{ (new \App\Models\StockMovement)->forceFill(['type' => $value])->typeLabel() }}</option>
                @endforeach
            </x-select>
        </div>
    </div>

    @if (! $product)
        <p class="text-body text-fg-muted">{{ __('Choose a product to see its stock history.') }}</p>
    @else
        @php($unitName = $product->units->first()->name)
        <div class="grid gap-4 sm:grid-cols-3">
            <x-stat :label="__('On hand')" :value="angka($product->stock_on_hand).' '.$unitName">
                {{ $product->inUnits($product->stock_on_hand) }}
                <x-low-stock-badge :product="$product" />
            </x-stat>
            <x-stat :label="__('In, 30 days')" :value="angka($in).' '.$unitName">{{ $product->inUnits($in) }}</x-stat>
            <x-stat :label="__('Out, 30 days')" :value="angka($out).' '.$unitName">{{ $product->inUnits($out) }}</x-stat>
        </div>

        <section class="tk-card overflow-hidden">
            <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Stock movements') }}</h2></div>
            @if ($movements->isEmpty())
                <p class="px-5 pb-5 text-body text-fg-muted">{{ __('No stock movements yet.') }}</p>
            @else
                {{-- Stacked rows on phones, a real table from 1024 px. --}}
                <div class="relative overflow-x-auto">
                <table class="tk-table max-lg:block">
                    <thead class="max-lg:hidden">
                        <tr>
                            <th scope="col">{{ __('When') }}</th>
                            <th scope="col">{{ __('Type') }}</th>
                            <th scope="col" class="r">{{ __('Change, in :unit', ['unit' => $unitName]) }}</th>
                            <th scope="col" class="r">{{ __('On hand after') }}</th>
                            <th scope="col">{{ __('By') }}</th>
                            <th scope="col">{{ __('Origin') }}</th>
                        </tr>
                    </thead>
                    <tbody class="max-lg:block">
                        @foreach ($movements as $movement)
                            <tr wire:key="movement-{{ $movement->id }}" class="max-lg:grid max-lg:grid-cols-[minmax(0,1fr)_auto] max-lg:gap-x-3 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-2.5 *:max-lg:border-0 *:max-lg:p-0">
                                <td class="whitespace-nowrap max-lg:order-3 max-lg:text-body-sm max-lg:text-fg-muted">{{ waktu($movement->created_at, $timeZone) }}</td>
                                <td class="max-lg:order-1">
                                    <span class="tk-pill-status {{ ['sale' => 'text-fg-muted', 'purchase' => 'text-success', 'adjustment' => 'text-warning', 'return' => 'text-primary', 'sync_gap' => 'text-danger'][$movement->type] }}">{{ $movement->typeLabel() }}</span>
                                </td>
                                <td class="r max-lg:order-2"><b class="{{ $movement->quantity > 0 ? 'text-success' : '' }}">{{ $movement->quantity > 0 ? '+' : '−' }}{{ angka(abs($movement->quantity)) }}</b></td>
                                <td class="r max-lg:order-4 max-lg:text-body-sm max-lg:text-fg-muted">
                                    <span class="lg:hidden">{{ __('After: :count', ['count' => angka($movement->stock_after)]) }}</span>
                                    <b class="max-lg:hidden">{{ angka($movement->stock_after) }}</b>
                                </td>
                                <td class="max-lg:order-6 max-lg:text-right max-lg:text-body-sm max-lg:text-fg-muted">{{ $movement->user->name }}</td>
                                <td class="text-fg-muted max-lg:order-5 max-lg:text-body-sm">{{ $movement->origin() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            @endif
        </section>

        {{ $movements->links('partials.pagination') }}
    @endif
</div>
