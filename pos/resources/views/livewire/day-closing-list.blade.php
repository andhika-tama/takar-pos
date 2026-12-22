{{-- Tutup kasir for the Owner: the last seven days. An open day shows no figure at all, not even "running" (CLOSE-2). --}}
<div class="flex flex-col gap-4 lg:gap-6">
    <x-page-head :title="__('Sales')" />

    @if ($unclosed)
        <x-banner :tone="'warning'">
            <b>{{ __(':date is not closed yet.', ['date' => $unclosed->translatedFormat('l j M')]) }}</b>
            {{ __('The cash difference of that day is not recorded yet. Close it from here: a cashier can close today only.') }}
        </x-banner>
    @endif

    {{-- Stacked rows on phones, a real table from 1024 px. --}}
    <section class="tk-card overflow-hidden max-lg:-mx-4 max-lg:rounded-none max-lg:border-x-0">
        <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Last 7 days') }}</h2></div>
        <div class="relative overflow-x-auto">
        <table class="tk-table max-lg:block lg:max-xl:[&_td]:px-2 lg:max-xl:[&_th]:px-2">
            <thead class="sr-only lg:not-sr-only">
                <tr>
                    <th scope="col">{{ __('Date') }}</th>
                    <th scope="col">{{ __('Closed by') }}</th>
                    <th scope="col">{{ __('Omzet') }}</th>
                    <th scope="col" class="r">{{ __('Sales count') }}</th>
                    <th scope="col">{{ __('Cash difference') }}</th>
                    <th scope="col"><span class="sr-only">{{ __('Open') }}</span></th>
                </tr>
            </thead>
            <tbody class="max-lg:block">
                @foreach ($days as ['date' => $date, 'closing' => $closing, 'totals' => $totals])
                    @php($key = $date->toDateString())
                    <tr wire:key="day-{{ $key }}" class="grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-1 px-4 py-3 max-lg:border-t max-lg:border-line lg:table-row lg:p-0">
                        <td class="max-lg:border-0 max-lg:p-0 xl:whitespace-nowrap">
                            <b id="day-{{ $key }}">{{ $date->translatedFormat('l j M') }}</b>
                            @if ($closing)
                                <span class="block text-body-sm text-fg-muted lg:hidden">{{ $closing->countedBy->name }} · {{ $closing->closedTime() }}</span>
                                <span class="block text-body-sm text-fg-muted lg:hidden">{{ __(':count transactions', ['count' => angka($totals['sales'])]) }} · {{ rupiah($totals['omzet']) }}</span>
                            @endif
                        </td>
                        <td class="max-lg:border-0 max-lg:p-0 {{ $closing ? 'hidden lg:table-cell' : '' }}">
                            @if ($closing)
                                <span class="text-fg-muted">{{ $closing->countedBy->name }} · {{ $closing->closedTime() }}</span>
                            @else
                                <span class="tk-badge tk-badge--warning"><x-icon.triangle-alert class="ic-xs" />{{ __('Not closed yet') }}</span>
                            @endif
                        </td>
                        <td class="hidden whitespace-nowrap lg:table-cell">{{ $totals ? rupiah($totals['omzet']) : '—' }}</td>
                        <td class="r hidden lg:table-cell">{{ $totals ? angka($totals['sales']) : '—' }}</td>
                        <td class="max-lg:border-0 max-lg:p-0 {{ $closing ? '' : 'hidden lg:table-cell' }}">
                            @if ($closing)
                                <x-selisih :amount="$closing->cash_variance" />
                            @else
                                <span class="text-fg-muted">—</span>
                            @endif
                        </td>
                        <td class="max-lg:col-start-2 max-lg:row-span-2 max-lg:row-start-1 max-lg:border-0 max-lg:p-0">
                            <a id="open-{{ $key }}" href="{{ route('closing', ['business_date' => $key]) }}" aria-labelledby="open-{{ $key }} day-{{ $key }}" class="tk-btn tk-btn--secondary h-11 whitespace-nowrap">
                                {{ $closing ? __('View') : __('Close now') }}
                            </a>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        </div>
        <p class="border-t border-line px-4 py-3 text-body-sm text-fg-muted lg:px-5">{{ __('A return or void made later is counted here on the day it was made, so an amount can differ from Reports.') }}</p>
    </section>

    {{-- A plain form, not wire:model.live: a date typed on the keyboard passes through years like 0002 first. --}}
    <form method="GET" action="{{ route('closing') }}" class="flex items-end gap-3">
        <div class="w-48"><x-field name="business_date" type="date" :label="__('Another date')" max="{{ $today }}" required /></div>
        <button type="submit" class="tk-btn tk-btn--secondary">{{ __('Open') }}</button>
    </form>
</div>
