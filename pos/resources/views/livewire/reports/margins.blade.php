{{-- RPT-1: gross margin per product. --}}
<section class="tk-card overflow-hidden" aria-labelledby="margin-title">
    <div class="tk-card__head flex-wrap max-lg:px-4">
        <h2 id="margin-title" class="tk-card__title">{{ __('Gross margin per product') }} <span class="text-body-sm font-semibold text-fg-muted">{{ $window }}</span></h2>
        <span class="text-body-sm text-fg-muted">{{ __('Omzet minus cost at the time of sale.') }}</span>
    </div>
    @if ($margins === [])
        <p class="border-t border-line px-4 py-3.5 text-fg-muted lg:px-5">{{ __('No sales in this period yet.') }}</p>
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. --}}
        <table class="tk-table block lg:table">
            <thead class="sr-only lg:not-sr-only">
                <tr>
                    <th scope="col">{{ __('Product') }}</th>
                    <th scope="col" class="r">{{ __('Sold (base units)') }}</th>
                    <th scope="col" class="r">{{ __('Omzet') }}</th>
                    <th scope="col" class="r">{{ __('Cost') }}</th>
                    <th scope="col" class="r">{{ __('Margin') }}</th>
                </tr>
            </thead>
            <tbody class="block lg:table-row-group">
                @foreach ($margins as $row)
                    @php($margin = $row['margin'] < 0 ? __('Loss :amount', ['amount' => rupiah(-$row['margin'])]) : rupiah($row['margin']))
                    <tr wire:key="margin-{{ $row['product_id'] }}" class="grid grid-cols-[1fr_auto] gap-x-3 px-4 py-2.5 max-lg:border-t max-lg:border-line max-lg:[&>td]:border-0 max-lg:[&>td]:p-0 lg:table-row lg:p-0">
                        <td class="font-bold">{{ $row['name'] }}</td>
                        <td class="r font-bold lg:hidden">{{ $margin }}</td>
                        <td class="col-span-2 text-body-sm text-fg-muted lg:hidden">
                            {{ __('Omzet') }} {{ rupiah($row['revenue']) }} · {{ __('Cost') }} {{ rupiah($row['cost']) }} · {{ __(':count sold (base units)', ['count' => angka($row['quantity'])]) }}
                        </td>
                        <td class="r max-lg:hidden">{{ angka($row['quantity']) }}</td>
                        <td class="r max-lg:hidden">{{ rupiah($row['revenue']) }}</td>
                        <td class="r max-lg:hidden">{{ rupiah($row['cost']) }}</td>
                        <td class="r max-lg:hidden">{{ $margin }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</section>
