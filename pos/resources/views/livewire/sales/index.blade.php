<div class="flex flex-col gap-4 lg:gap-6" x-data="{ filters: false }" x-init="filters = $wire.cashier !== '' || $wire.method !== ''">
    <x-page-head :title="__('Sales')" :sub="$summary['omzet'] === null
        ? __(':range: :count transactions. Omzet per payment method appears after day closing.', ['range' => $range, 'count' => angka($summary['count'])])
        : __(':range: :count transactions · :amount net', ['range' => $range, 'count' => angka($summary['count']), 'amount' => rupiah($summary['omzet'])])">
        <x-slot:actions>
            <button type="button" @click="filters = ! filters" :aria-expanded="filters" aria-controls="sales-filters" aria-label="{{ __('Filter') }}" class="tk-iconbtn tk-iconbtn--plain lg:hidden">
                <x-icon.filter class="ic" />
            </button>
        </x-slot:actions>
    </x-page-head>

    <div id="sales-filters" class="grid grid-cols-2 items-end gap-3 lg:flex lg:flex-wrap" :class="filters || 'max-lg:hidden'">
        {{-- A form, not wire:model.live: a date typed on the keyboard passes through years like 0002 first. --}}
        <form wire:submit="$refresh" class="col-span-2 grid grid-cols-2 items-end gap-3 lg:flex">
            <div class="lg:w-40"><x-field name="from" type="date" :label="__('From')" wire:model="from" /></div>
            <div class="lg:w-40"><x-field name="to" type="date" :label="__('Until')" wire:model="to" /></div>
            <button type="submit" class="tk-btn tk-btn--secondary max-lg:col-span-2">{{ __('Show') }}</button>
        </form>
        <div class="col-span-2 lg:w-45">
            <x-select name="cashier" :label="__('Cashier')" wire:model.live="cashier">
                <option value="">{{ __('All cashiers') }}</option>
                @foreach ($cashiers as $option)
                    <option value="{{ $option->id }}" wire:key="cashier-option-{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </x-select>
        </div>
        <div class="tk-field col-span-2">
            <span class="text-[15px] font-semibold">{{ __('Payment') }}</span>
            <div class="tk-seg" role="group" aria-label="{{ __('Payment') }}">
                @foreach (['' => __('All'), 'tunai' => __('Cash'), 'qris' => __('QRIS')] as $value => $label)
                    <button type="button" class="max-lg:flex-1" wire:key="method-{{ $value }}" wire:click="$set('method', '{{ $value }}')" aria-pressed="{{ $method === $value ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
        </div>
        <a href="{{ route('exports.sales', ['from' => $from, 'to' => $to, 'cashier' => $cashier, 'method' => $method]) }}" class="tk-btn tk-btn--secondary col-span-2 lg:ml-auto">
            <x-icon.download class="ic-sm" />{{ __('Download Excel') }}
        </a>
    </div>

    {{-- The phone's header has no room for the sub line. --}}
    <p class="-mt-1 flex items-baseline justify-between gap-3 lg:hidden">
        <span class="font-bold">{{ $range }}</span>
        <span class="text-body-sm text-fg-muted">{{ __(':count transactions', ['count' => angka($summary['count'])]) }}@if ($summary['omzet'] !== null) · <b class="text-fg">{{ rupiah($summary['omzet']) }}</b>@endif</span>
    </p>
    @if ($summary['omzet'] === null)
        <p class="-mt-3 text-body-sm text-fg-muted lg:hidden">{{ __('Omzet per payment method appears after day closing.') }}</p>
    @endif

    @if ($sales->isEmpty())
        <x-empty icon="receipt" :title="__('No sales match these filters.')" />
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. The number's link covers the whole row. --}}
        <div class="tk-card overflow-hidden max-lg:-mx-4 max-lg:rounded-none max-lg:border-x-0">
            <div class="relative overflow-x-auto">
                <table class="tk-table max-lg:block">
                    <thead class="sr-only lg:not-sr-only">
                        <tr>
                            <th scope="col">{{ __('No.') }}</th>
                            <th scope="col">{{ __('When') }}</th>
                            <th scope="col">{{ __('Cashier') }}</th>
                            <th scope="col">{{ __('Device') }}</th>
                            <th scope="col">{{ __('Paid by') }}</th>
                            <th scope="col">{{ __('Status') }}</th>
                            <th scope="col" class="r">{{ __('Total') }}</th>
                            <th scope="col"><span class="sr-only">{{ __('Open') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="max-lg:block">
                        @foreach ($sales as $sale)
                            @php
                                $time = $sale->sold_at->copy()->setTimezone($timeZone)->translatedFormat($singleDay ? 'H.i' : 'j M H.i');
                                $method = $sale->payment->method === 'qris' ? __('QRIS') : __('Cash');
                            @endphp
                            <tr wire:key="sale-{{ $sale->id }}" class="relative flex flex-wrap items-center gap-x-3 px-4 py-3 max-lg:border-b max-lg:border-line lg:table-row lg:p-0">
                                <td class="min-w-0 flex-1 max-lg:border-0 max-lg:p-0 lg:whitespace-nowrap">
                                    <a href="{{ route('sales.show', $sale) }}" class="font-bold after:absolute after:inset-0">{{ $sale->number }}</a>
                                    <span class="text-fg-muted lg:hidden">· {{ $time }}</span>
                                    <span class="block text-body-sm text-fg-muted lg:hidden">{{ $sale->cashier->name }} · {{ $method }} · {{ __(':count items', ['count' => angka((int) $sale->item_count)]) }}@if ($sale->device) · {{ __('offline') }}@endif</span>
                                </td>
                                <td class="hidden whitespace-nowrap lg:table-cell">
                                    {{ $time }}
                                    @if ($sale->device)
                                        <span title="{{ __('Made offline') }}" class="ml-1 inline-flex align-[-3px] text-fg-muted"><x-icon.wifi-off class="ic-xs" /><span class="sr-only">{{ __('Made offline') }}</span></span>
                                    @endif
                                </td>
                                <td class="hidden whitespace-nowrap lg:table-cell">{{ $sale->cashier->name }}</td>
                                <td class="hidden text-fg-muted lg:table-cell">{{ $sale->device?->label ?? '—' }}</td>
                                <td class="hidden lg:table-cell">{{ $method }}</td>
                                <td class="order-last w-full max-lg:border-0 max-lg:p-0">
                                    <div class="flex flex-wrap items-center gap-1 max-lg:justify-end">
                                        @if ($sale->is_voided)
                                            <span class="tk-badge tk-badge--danger"><x-icon.circle-x class="ic-xs" />{{ __('Voided') }}</span>
                                        @elseif ($sale->has_returns)
                                            <span class="tk-badge tk-badge--warning"><x-icon.triangle-alert class="ic-xs" />{{ __('Has returns') }}</span>
                                        @else
                                            <span class="text-fg-muted max-lg:hidden">{{ __('Completed') }}</span>
                                        @endif
                                        @include('livewire.sales.offline-marks', ['sale' => $sale, 'deviceClass' => 'lg:hidden'])
                                    </div>
                                </td>
                                <td class="r whitespace-nowrap max-lg:border-0 max-lg:p-0">
                                    @if ($sale->is_voided)
                                        <s class="text-money-sm text-fg-muted">{{ rupiah($sale->grand_total) }}</s>
                                    @else
                                        <b class="text-money-sm">{{ rupiah($sale->grand_total - (int) $sale->refunded) }}</b>
                                    @endif
                                </td>
                                <td class="hidden lg:table-cell"><span class="tk-iconbtn tk-iconbtn--plain" aria-hidden="true"><x-icon.chevron-right class="ic-sm" /></span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line px-4 py-3 text-body-sm text-fg-muted">
                <span class="flex items-center gap-1.5"><x-icon.wifi-off class="ic-xs" />{{ __('= made offline, sent later') }}</span>
                <span>{{ __(':from–:to of :total', ['from' => angka($sales->firstItem()), 'to' => angka($sales->lastItem()), 'total' => angka($sales->total())]) }}</span>
            </div>
        </div>

        {{ $sales->links('partials.pagination') }}
    @endif
</div>
