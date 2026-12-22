{{-- Products to order: a table from 1024 px, stacked rows below. A second row under each product keeps the reason, the
     forecast and the 4-week average in view (RST-2, RST-4, RST-7). Without a supplier there is nothing to set. --}}
<table class="tk-table max-lg:block lg:table-fixed">
    <colgroup class="max-lg:hidden"><col class="w-[27%]"><col class="w-[10%]"><col class="w-[10%]"><col class="w-[19%]"><col class="w-[22%]"><col class="w-[12%]"></colgroup>
    <thead class="max-lg:hidden">
        <tr>
            <th scope="col">{{ __('Product') }}</th>
            <th scope="col" class="r">{{ __('Stock') }}</th>
            <th scope="col" class="r">{{ __('Sold/day') }}</th>
            <th scope="col">{{ __('Why') }}</th>
            <th scope="col" class="r">{{ __('Buy') }}</th>
            <th scope="col" class="r">{{ __('Estimated') }}</th>
        </tr>
    </thead>
    @foreach ($rows as $row)
        <tbody wire:key="result-{{ $row['id'] }}" class="max-lg:block max-lg:border-t max-lg:border-line">
            <tr class="max-lg:flex max-lg:flex-wrap max-lg:items-center max-lg:gap-x-3 max-lg:gap-y-2 max-lg:px-5 max-lg:pt-3 *:max-lg:border-0 *:max-lg:p-0">
                <td class="font-semibold max-lg:w-full">{{ $row['name'] }}</td>
                <td class="r">
                    <span class="text-body-sm text-fg-muted lg:hidden">{{ __('Stock') }}</span>
                    @if ($row['low'])
                        <span class="tk-badge {{ $row['stock'] > 0 ? 'tk-badge--warning' : 'tk-badge--danger' }}">
                            <x-dynamic-component :component="$row['stock'] > 0 ? 'icon.triangle-alert' : 'icon.circle-x'" class="ic-xs" />{{ angka($row['stock']) }}
                            <span class="sr-only">{{ $row['stock'] > 0 ? __('Low stock') : __('Out of stock') }}</span>
                        </span>
                    @else
                        <span>{{ angka($row['stock']) }}</span>
                    @endif
                </td>
                <td class="r text-fg-muted"><span class="text-body-sm lg:hidden">{{ __('Sold/day') }}</span> {{ $row['perDay'] }}</td>
                <td>{{ $row['why'] }}</td>
                <td class="r">
                    @if ($row['draftSupplierId'])
                        <a href="{{ route('restock.orders', ['supplier' => $row['draftSupplierId']]) }}" class="tk-btn tk-btn--ghost px-0">{{ __('Already on a draft') }}</a>
                    @elseif (! $row['hasSupplier'])
                        <a href="{{ route('products', ['edit' => $row['productId']]) }}" aria-label="{{ __('Choose a supplier for :name', ['name' => $row['name']]) }}"
                            class="tk-btn tk-btn--ghost px-0">{{ __('Choose a supplier') }}</a>
                    @elseif (! $row['orderable'])
                        <span class="tk-badge tk-badge--neutral">{{ __('Inactive') }}</span>
                    @else
                        <div class="inline-flex flex-col items-start gap-1 lg:items-end">
                        @if ($row['ordered'])
                            <span class="tk-badge tk-badge--neutral">{{ __('Ordered') }}</span>
                        @endif
                        <div class="tk-stepper">
                            <button type="button" wire:click="step({{ $row['productId'] }}, -1)" @disabled($row['packs'] === 0)
                                aria-label="{{ __('Decrease quantity of :name', ['name' => $row['name']]) }}" class="disabled:opacity-40"><x-icon.minus class="ic-sm" /></button>
                            <output class="min-w-24 text-body-sm font-bold">{{ $row['order'] }}</output>
                            <button type="button" wire:click="step({{ $row['productId'] }}, 1)"
                                aria-label="{{ __('Increase quantity of :name', ['name' => $row['name']]) }}"><x-icon.plus class="ic-sm" /></button>
                        </div>
                        </div>
                    @endif
                </td>
                <td class="r text-money-sm max-lg:ml-auto">{{ $row['orderable'] ? rupiah($row['estimate']) : '—' }}</td>
            </tr>
            <tr class="max-lg:block">
                <td colspan="6" class="border-t-0 pt-0 text-body-sm text-fg-muted max-lg:block max-lg:px-5 max-lg:pt-2 max-lg:pb-3">
                    {{ $row['reason'] }}<br>{{ implode(' · ', array_filter([$row['forecast'], $row['baseline'], $row['method']])) }}
                </td>
            </tr>
        </tbody>
    @endforeach
</table>
