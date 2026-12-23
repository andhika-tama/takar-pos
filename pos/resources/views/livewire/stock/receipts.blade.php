<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0 {{ $showForm ? 'hidden' : 'lg:hidden' }}">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Record goods received') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    {{-- MRG-1: a warning only. Takar never changes a price itself. --}}
    @if ($warnings)
        <x-banner :tone="'warning'" role="status">
            <p><b>{{ __('Low margin') }}</b></p>
            <ul class="flex flex-col gap-1">
                @foreach ($warnings as $warning)
                    <li wire:key="warning-{{ $loop->index }}">{{ __(':product (:unit): margin :margin. To keep the minimum, sell at :price or more.', ['product' => $warning['product'], 'unit' => $warning['unit'], 'margin' => $warning['margin'], 'price' => rupiah($warning['suggested'])]) }}</li>
                @endforeach
            </ul>
            {{-- One button per product, named when there are several. --}}
            @php($low = collect($warnings)->unique('id'))
            <div class="mt-2 flex flex-wrap gap-2">
                @foreach ($low as $warning)
                    <a href="{{ route('products', ['edit' => $warning['id']]) }}" wire:key="price-{{ $warning['id'] }}" class="tk-btn tk-btn--secondary h-auto min-h-12 py-2 whitespace-normal">{{ __('Change the sell price') }}@if ($low->count() > 1): {{ $warning['product'] }}@endif</a>
                @endforeach
            </div>
        </x-banner>
    @endif

    {{-- Two columns only from 1440 px: below that the product choice in the line table gets too narrow. --}}
    <x-list-form form-first :open="$showForm" :title="__('Record goods received')" class="min-[1440px]:grid-cols-[minmax(0,5fr)_minmax(260px,2fr)]">
        <div class="grid gap-4 lg:grid-cols-2">
            <x-select name="supplier_id" :label="__('Supplier')" wire:model="supplier_id">
                <option value="">{{ __('Choose a supplier') }}</option>
                @foreach ($suppliers as $supplier)
                    <option value="{{ $supplier->id }}" wire:key="supplier-option-{{ $supplier->id }}">{{ $supplier->name }}</option>
                @endforeach
            </x-select>
            @if ($suppliers->isEmpty())
                <p class="-mt-2 text-body-sm text-fg-muted lg:col-span-2 lg:mt-0">
                    {{ __('There are no suppliers yet.') }}
                    <a href="{{ route('suppliers') }}" class="text-primary underline underline-offset-4">{{ __('Add a supplier first.') }}</a>
                </p>
            @endif
        </div>

        {{-- CAT-6: narrows every line's product choice; a scan fills the next line. --}}
        <x-product-search :capped="$capped" />

        {{-- UNIT-5: any unit; stock rises by quantity × the unit's size, and the cost per base unit is set. --}}
        {{-- While a removal is out the rows move: inert refuses typing that the reply would overwrite. --}}
        <table wire:loading.attr="inert" wire:target="removeLine" class="tk-table -mx-5 w-[calc(100%+40px)] max-lg:block lg:table-fixed lg:[&_td]:px-2 lg:[&_th]:px-2 lg:[&_td:first-child]:pl-5 lg:[&_th:first-child]:pl-5 lg:[&_td:last-child]:px-0">
            {{-- Fixed figure columns, so a 4-digit quantity fits; the product choice takes the rest. --}}
            <colgroup><col><col class="w-22"><col class="w-32"><col class="w-38"><col class="w-11"></colgroup>
            <thead class="max-lg:hidden">
                <tr>
                    <th scope="col">{{ __('Product and unit') }}</th>
                    <th scope="col">{{ __('Quantity') }}</th>
                    <th scope="col" class="r">{{ __('Cost per unit') }}</th>
                    <th scope="col" class="r">{{ __('Subtotal') }}</th>
                    <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody class="max-lg:block">
                @foreach ($lines as $i => $line)
                    <tr wire:key="line-{{ $i }}" class="max-lg:grid max-lg:grid-cols-2 max-lg:items-start max-lg:gap-3 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-3 *:max-lg:border-0 *:max-lg:p-0">
                        <td class="max-lg:col-span-2 lg:[&_label]:sr-only">
                            <x-select :name="'lines.'.$i.'.product_unit_id'" :label="__('Product and unit')" wire:model="lines.{{ $i }}.product_unit_id" class="h-11">
                                <option value="">{{ __('Choose a product') }}</option>
                                @foreach ($products as $product)
                                    <optgroup label="{{ $product->name }}" wire:key="line-{{ $i }}-product-{{ $product->id }}">
                                        @foreach ($product->units as $unit)
                                            <option value="{{ $unit->id }}">{{ $product->name }} · {{ $unit->name }}@if ($unit->factor > 1) ({{ angka($unit->factor) }} {{ $product->units->first()->name }})@endif</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </x-select>
                        </td>
                        <td class="lg:[&_label]:sr-only">
                            <x-field :name="'lines.'.$i.'.quantity'" :label="__('Quantity')" wire:model.live.blur="lines.{{ $i }}.quantity" inputmode="numeric" autocomplete="off" class="h-11" />
                        </td>
                        <td class="lg:[&_label]:sr-only">
                            <x-field :name="'lines.'.$i.'.unit_cost'" :label="__('Cost per unit')" wire:model.live.blur="lines.{{ $i }}.unit_cost" inputmode="numeric" autocomplete="off" class="h-11 font-semibold lg:text-right" />
                        </td>
                        <td class="r max-lg:flex max-lg:flex-wrap max-lg:items-center max-lg:gap-x-2">
                            <span class="text-fg-muted lg:hidden">{{ __('Subtotal') }}</span>
                            <b>{{ $subtotals[$i] === null ? '—' : rupiah($subtotals[$i]) }}</b>
                        </td>
                        <td class="max-lg:text-right">
                            @if (count($lines) > 1)
                                <button type="button" x-data x-on:click="const add = $el.closest('form').querySelector('[data-add-line]'); $wire.removeLine({{ $i }}).then(() => setTimeout(() => add.focus()))" aria-label="{{ __('Remove line') }}" class="tk-iconbtn tk-iconbtn--plain text-fg-muted">
                                    <x-icon.trash-2 class="ic-sm" />
                                </button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div>
            <button type="button" wire:click="addLine" data-add-line class="tk-btn tk-btn--ghost px-0"><x-icon.plus class="ic-sm" />{{ __('Add line') }}</button>
        </div>

        <x-slot:footer class="!justify-between">
            <span class="max-lg:order-first max-lg:w-full">
                <span class="text-body-sm text-fg-muted">{{ __('Total · :count lines', ['count' => angka(count(array_filter($subtotals, fn ($subtotal) => $subtotal !== null)))]) }}</span><br>
                <span class="text-money-lg font-extrabold">{{ rupiah(array_sum($subtotals)) }}</span>
            </span>
            <button type="submit" class="tk-btn tk-btn--primary tk-btn--lg max-lg:h-12 max-lg:flex-1 max-lg:px-3 max-lg:text-label">{{ __('Save goods received') }}</button>
        </x-slot:footer>

        <x-slot:list>
            <section class="tk-card">
                <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Latest receipts') }}</h2></div>
                <div class="px-5 pt-1 pb-5">
                    @if ($receipts->isEmpty())
                        <p class="text-body text-fg-muted">{{ __('No goods received yet.') }}</p>
                    @else
                        <ul>
                            @foreach ($receipts as $receipt)
                                <li wire:key="receipt-{{ $receipt->id }}" class="border-t border-line py-2.5">
                                    <b class="block font-semibold">{{ $receipt->supplier->name }} · {{ rupiah($receipt->items->sum(fn ($item) => $item->quantity * $item->unit_cost)) }}</b>
                                    <span class="text-body-sm text-fg-muted">{{ waktu($receipt->created_at, $timeZone) }} · {{ __(':count lines', ['count' => $receipt->items->count()]) }} · {{ $receipt->user->name }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        </x-slot:list>
    </x-list-form>
</div>
