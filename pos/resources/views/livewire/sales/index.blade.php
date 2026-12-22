<div class="flex flex-col gap-4">
    <x-page-head :title="__('Sales')" />

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
        <x-field name="from" type="date" :label="__('From')" wire:model.live="from" />
        <x-field name="to" type="date" :label="__('Until')" wire:model.live="to" />
        <div class="col-span-2 lg:col-span-1">
            <x-select name="cashier" :label="__('Cashier')" wire:model.live="cashier">
                <option value="">{{ __('All cashiers') }}</option>
                @foreach ($cashiers as $option)
                    <option value="{{ $option->id }}" wire:key="cashier-option-{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </x-select>
        </div>
    </div>

    <div>
        <a href="{{ route('exports.sales', ['from' => $from, 'to' => $to, 'cashier' => $cashier]) }}" class="inline-flex h-12 items-center gap-2 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">{{ __('Download Excel') }}</a>
    </div>

    @if ($sales->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No sales match these filters.') }}</p>
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. --}}
        <table class="w-full bg-surface">
            <thead class="sr-only lg:not-sr-only">
                <tr class="bg-surface-muted text-left text-body-sm">
                    <th scope="col" class="h-11 px-4">{{ __('Number') }}</th>
                    <th scope="col" class="px-4">{{ __('When') }}</th>
                    <th scope="col" class="px-4">{{ __('Cashier') }}</th>
                    <th scope="col" class="px-4">{{ __('Payment') }}</th>
                    <th scope="col" class="px-4">{{ __('Device') }}</th>
                    <th scope="col" class="px-4">{{ __('Status') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Total') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($sales as $sale)
                    <tr wire:key="sale-{{ $sale->id }}" class="grid grid-cols-2 gap-x-3 gap-y-1 p-4 lg:table-row lg:p-0">
                        <td class="lg:px-4">
                            <a href="{{ route('sales.show', $sale) }}" class="inline-flex h-11 items-center text-label text-primary underline">{{ $sale->number }}</a>
                        </td>
                        <td class="text-right text-label tabular-nums lg:hidden">{{ rupiah($sale->grand_total) }}</td>
                        <td class="col-span-2 text-body-sm text-fg-muted lg:px-4 lg:text-body lg:text-fg">
                            {{ waktu($sale->sold_at, $timeZone) }}
                            <span class="lg:hidden">· {{ $sale->cashier->name }} · {{ $sale->payment->method === 'qris' ? __('QRIS') : __('Cash') }}</span>
                        </td>
                        <td class="hidden px-4 lg:table-cell">{{ $sale->cashier->name }}</td>
                        <td class="hidden px-4 lg:table-cell">{{ $sale->payment->method === 'qris' ? __('QRIS') : __('Cash') }}</td>
                        <td class="hidden px-4 lg:table-cell {{ $sale->device ? '' : 'text-fg-muted' }}">{{ $sale->device?->label ?? '—' }}</td>
                        <td class="col-span-2 flex flex-wrap gap-1 lg:table-cell lg:px-4">
                            @if ($sale->is_voided)
                                <span class="inline-flex items-center gap-1 rounded-sm bg-danger-subtle px-2 py-0.5 text-body-sm text-danger">
                                    <x-icon.circle-x class="size-4" />{{ __('Voided') }}
                                </span>
                            @elseif ($sale->has_returns)
                                <span class="inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-body-sm text-warning">
                                    <x-icon.triangle-alert class="size-4" />{{ __('Has returns') }}
                                </span>
                            @endif
                            @include('livewire.sales.offline-marks', ['sale' => $sale, 'deviceClass' => 'lg:hidden'])
                        </td>
                        <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ rupiah($sale->grand_total) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        {{ $sales->links('partials.pagination') }}
    @endif
</div>
