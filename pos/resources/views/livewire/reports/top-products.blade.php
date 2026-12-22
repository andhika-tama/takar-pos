{{-- RPT-1: the ten best products of the window, by omzet, with their margin in it. MRG-1 flags the product. --}}
<section class="tk-card overflow-hidden" aria-labelledby="top-title">
    <div class="tk-card__head flex-wrap max-lg:px-4">
        <h2 id="top-title" class="tk-card__title">{{ __('Products with the highest omzet') }} <span class="text-body-sm font-semibold text-fg-muted">{{ $window }}</span></h2>
        <span class="text-body-sm text-fg-muted">{{ __('Products below the minimum margin are flagged') }}</span>
    </div>
    @if ($top === [])
        <p class="border-t border-line px-4 py-3.5 text-fg-muted lg:px-5">{{ __('No sales in this period yet.') }}</p>
    @else
        <table class="tk-table block lg:table lg:table-fixed">
            <colgroup><col class="w-[6%]"><col class="w-[54%]"><col class="w-[22%]"><col class="w-[18%]"></colgroup>
            <thead class="sr-only lg:not-sr-only">
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">{{ __('Product') }}</th>
                    <th scope="col" class="r">{{ $grain === 'year' ? __('Omzet :year', ['year' => $selected]) : __('Omzet') }}</th>
                    <th scope="col" class="r">{{ __('Margin') }}</th>
                </tr>
            </thead>
            <tbody class="block lg:table-row-group">
                @foreach ($top as $row)
                    @php($percent = $row['revenue'] > 0 ? number_format($row['margin'] * 100 / $row['revenue'], 1, ',', '.').'%' : '—')
                    <tr wire:key="top-{{ $row['product_id'] }}" class="grid grid-cols-[1.75rem_1fr_auto] gap-x-2 px-4 py-2.5 max-lg:border-t max-lg:border-line max-lg:[&>td]:border-0 max-lg:[&>td]:p-0 lg:table-row lg:p-0">
                        <td class="row-span-2 font-bold text-fg-muted">{{ $loop->iteration }}</td>
                        <td>
                            <span class="block font-bold">{{ $row['name'] }}</span>
                            <span class="block text-body-sm text-fg-muted">{{ __(':count sold (base units)', ['count' => angka($row['quantity'])]) }}</span>
                        </td>
                        <td class="r">{{ rupiah($row['revenue']) }}</td>
                        <td class="r col-start-2 col-end-4 max-lg:text-left">
                            <span class="text-body-sm text-fg-muted lg:hidden">{{ __('Margin') }}</span>
                            @if (isset($lowMargin[$row['product_id']]))
                                <span class="tk-badge tk-badge--warning"><x-icon.triangle-alert class="ic-xs" />{{ $percent }} · {{ __('Low margin') }}</span>
                            @else
                                {{ $percent }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</section>
