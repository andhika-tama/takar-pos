{{-- RPT-1: gross margin per product. On Beranda until Laporan takes it (T4.13). --}}
<section aria-labelledby="margin-title" class="flex flex-col gap-3">
    <div>
        <h2 id="margin-title" class="text-title">{{ __('Gross margin per product') }}</h2>
        <p class="text-body-sm text-fg-muted">{{ __('Omzet minus cost at the time of sale.') }} · {{ $window }}</p>
    </div>
    @if ($margins === [])
        <p class="text-body text-fg-muted">{{ __('No sales in this period yet.') }}</p>
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. --}}
        <table class="w-full bg-surface">
            <thead class="sr-only lg:not-sr-only">
                <tr class="bg-surface-muted text-left text-body-sm">
                    <th scope="col" class="h-11 px-4">{{ __('Product') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Sold (base units)') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Omzet') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Cost') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Margin') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($margins as $row)
                    @php($margin = $row['margin'] < 0 ? __('Loss :amount', ['amount' => rupiah(-$row['margin'])]) : rupiah($row['margin']))
                    <tr wire:key="margin-{{ $row['product_id'] }}" class="grid grid-cols-2 gap-x-3 gap-y-1 p-4 lg:table-row lg:p-0">
                        <td class="text-label lg:h-11 lg:px-4">{{ $row['name'] }}</td>
                        <td class="text-right text-money-sm tabular-nums lg:hidden">{{ $margin }}</td>
                        <td class="col-span-2 text-body-sm text-fg-muted tabular-nums lg:hidden">
                            {{ __('Omzet') }} {{ rupiah($row['revenue']) }} · {{ __('Cost') }} {{ rupiah($row['cost']) }} · {{ __(':count sold (base units)', ['count' => angka($row['quantity'])]) }}
                        </td>
                        <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ angka($row['quantity']) }}</td>
                        <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ rupiah($row['revenue']) }}</td>
                        <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ rupiah($row['cost']) }}</td>
                        <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ $margin }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</section>
