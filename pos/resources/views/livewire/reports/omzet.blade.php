<div class="flex flex-col gap-4 lg:gap-6">
    <x-page-head :title="__('Reports')" :sub="__('Net of voids and returns, without sales tax.')" :tab="$tab" :tab-query="$tabQuery">
        <x-slot:actions>
            <a href="{{ route('exports.sales', $export) }}" class="tk-btn tk-btn--secondary max-lg:px-3">
                <x-icon.download class="ic-sm" /><span class="max-lg:sr-only">{{ __('Download Excel') }}</span>
            </a>
        </x-slot:actions>
    </x-page-head>
    <p class="text-body-sm text-fg-muted lg:hidden">{{ __('Net of voids and returns, without sales tax.') }}</p>

    <div class="flex flex-wrap items-center gap-3">
        <div class="tk-seg" role="group" aria-label="{{ __('Period') }}">
            @foreach (['day' => __('Day'), 'week' => __('Week'), 'month' => __('Month'), 'year' => __('Year')] as $value => $label)
                <button type="button" wire:key="seg-{{ $value }}" wire:click="$set('grain', '{{ $value }}')" aria-pressed="{{ $grain === $value ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
        @if ($grain === 'year')
            <select wire:model.live="year" aria-label="{{ __('Year') }}" class="tk-input tk-select w-40">
                @foreach ($years as $option)
                    <option value="{{ $option }}" wire:key="year-{{ $option }}" @selected($option === $selected)>{{ $option }}</option>
                @endforeach
            </select>
        @endif
    </div>

    @if ($tab === 'produk')
        @include('livewire.reports.margins')
    @elseif ($tab === 'jam')
        @include('livewire.reports.hourly-heatmap')
    @else
        @php($profit = $cards['profit'])
        @if ($grain === 'year' && $overLimit)
            <x-banner :tone="'warning'" role="alert">{{ __('Cumulative omzet is above Rp4.800.000.000. Check with a tax adviser whether you still qualify for PPh Final 0,5%.') }}</x-banner>
        @endif

        <div class="grid gap-3 lg:grid-cols-2 lg:gap-4 xl:grid-cols-4">
            <x-stat hero :label="$grain === 'year' ? __('Omzet :year', ['year' => $selected]) : __('Omzet').' · '.$window" :value="rupiah($cards['omzet'])">
                @if ($cards['change'] !== null)
                    @if ($cards['change'] !== 0)
                        <x-dynamic-component :component="'icon.'.($cards['change'] > 0 ? 'trending-up' : 'trending-down')" class="ic-xs" />
                        <span class="sr-only">{{ $cards['change'] > 0 ? __('Up') : __('Down') }}</span>
                    @endif
                    {{ __(':percent% from :year, same period', ['percent' => abs($cards['change']), 'year' => $selected - 1]) }}
                @endif
            </x-stat>
            <x-stat :label="__('Gross profit')" :value="$profit['margin'] < 0 ? __('Loss :amount', ['amount' => rupiah(-$profit['margin'])]) : rupiah($profit['margin'])">
                @if ($profit['revenue'] > 0)
                    {{ __('average margin :percent%', ['percent' => number_format($profit['margin'] * 100 / $profit['revenue'], 1, ',', '.')]) }}
                @endif
            </x-stat>
            <x-stat :label="__('Sales count')" :value="angka($cards['sales'])">
                @if ($cards['sales'] > 0)
                    {{ __('average :amount', ['amount' => rupiah(intdiv($cards['omzet'] * 2 + $cards['sales'], $cards['sales'] * 2))]) }}
                @endif
            </x-stat>
            <x-stat :label="match ($grain) { 'day' => __('Best day'), 'week' => __('Best week'), default => __('Best month') }" :value="$cards['best']['label'] ?? '—'">
                @if ($cards['best'])
                    {{ rupiah($cards['best']['amount']) }}
                @endif
            </x-stat>
        </div>

        @if ($grain === 'year')
            <div class="grid items-start gap-4 xl:grid-cols-[minmax(0,2fr)_minmax(300px,1fr)]">
                <section class="tk-card" aria-labelledby="year-chart-title">
                    <div class="tk-card__head flex-wrap max-lg:px-4">
                        <h2 id="year-chart-title" class="tk-card__title">{{ __('Omzet per month') }} <span class="text-body-sm font-semibold text-fg-muted">{{ __('million rupiah') }}</span></h2>
                        @if ($selected === $thisDay->year)
                            <span class="text-body-sm text-fg-muted">{{ __(':month: up to :date', ['month' => $thisDay->translatedFormat('F'), 'date' => $thisDay->translatedFormat('j M')]) }}</span>
                        @endif
                    </div>
                    <div class="px-3 pt-2 pb-4 lg:px-5 lg:pb-5">
                        <div class="tk-bars h-[210px] gap-1 lg:gap-3" role="img" aria-label="{{ implode('; ', array_column($columns, 'text')) }}">
                            @foreach ($columns as $column)
                                <div class="tk-bars__col min-w-0" wire:key="month-bar-{{ $selected }}-{{ $loop->index }}">
                                    <span class="text-[11px] font-bold whitespace-nowrap {{ $column['running'] ? 'text-fg-muted' : '' }}">{{ $column['value'] }}</span>
                                    <div class="tk-bars__bar h-[calc(var(--share)*165px)] {{ $column['running'] ? 'border border-dashed border-heat-3 bg-heat-2' : ($column['best'] ? 'tk-bars__bar--today' : '') }}" style="--share: {{ $column['share'] }}"></div>
                                    <span class="tk-bars__lbl lg:hidden">{{ $column['letter'] }}</span>
                                    <span class="tk-bars__lbl max-lg:hidden">{{ $column['label'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </section>

                <section class="tk-card overflow-hidden" aria-labelledby="pph-title">
                    <div class="tk-card__head max-lg:px-4">
                        <h2 id="pph-title" class="tk-card__title">{{ __('Estimated PPh Final 0,5%') }}</h2>
                    </div>
                    <div class="flex flex-col gap-4 px-4 pt-1 pb-5 lg:px-5">
                        @php($total = end($months)['cumulative'])
                        <div>
                            <p class="text-body-sm font-semibold text-fg-muted">{{ __('Cumulative omzet :year', ['year' => $selected]) }}</p>
                            <p class="text-money-lg">{{ rupiah($total) }}</p>
                        </div>
                        {{-- The tax-free part against the taxed part. --}}
                        @php($free = $total > 0 ? intdiv(min($total, \App\Support\SalesReport::PPH_FREE_OMZET) * 100, $total) : 100)
                        <div class="flex h-2.5 gap-0.5 overflow-hidden rounded-full" aria-hidden="true">
                            <div class="bg-heat-2" style="width: {{ $free }}%"></div>
                            <div class="flex-1 bg-primary"></div>
                        </div>
                        <p class="text-body-sm text-fg-muted">{{ __('PPh Final 0,5% is estimated on the part of cumulative omzet above Rp500.000.000 in the calendar year, assuming an individual owner.') }}</p>
                        <div class="flex items-baseline justify-between gap-3 border-t border-line pt-3">
                            <span class="font-semibold">{{ __('Estimated tax') }}</span>
                            <span class="text-money-md">{{ rupiah($pph) }}</span>
                        </div>
                        <p class="text-body-sm text-fg-muted">{{ __('Not tax advice.') }}</p>
                    </div>
                </section>
            </div>
        @else
            @include('livewire.reports.omzet-chart')
            @include('livewire.reports.period-compare')
        @endif

        @include('livewire.reports.top-products')

        @if ($grain === 'year')
            <section class="tk-card overflow-hidden" aria-labelledby="months-title">
                <div class="tk-card__head max-lg:px-4"><h2 id="months-title" class="tk-card__title">{{ __('Month by month') }}</h2></div>
                {{-- Stacked rows on phones, a real table from 1024 px. --}}
                <table class="tk-table block lg:table">
                    <thead class="sr-only lg:not-sr-only">
                        <tr>
                            <th scope="col">{{ __('Month') }}</th>
                            <th scope="col" class="r">{{ __('Omzet') }}</th>
                            <th scope="col" class="r">{{ __('Cumulative') }}</th>
                            <th scope="col" class="r">{{ __('PPh Final estimate') }}</th>
                        </tr>
                    </thead>
                    <tbody class="block lg:table-row-group">
                        @foreach ($months as $month)
                            <tr wire:key="month-{{ $month['month'] }}" class="grid grid-cols-2 gap-x-3 px-4 py-2.5 max-lg:border-t max-lg:border-line max-lg:[&>td]:border-0 max-lg:[&>td]:p-0 lg:table-row lg:p-0">
                                <td class="font-bold">{{ $month['name'] }}</td>
                                <td class="r">{{ rupiah($month['omzet']) }}</td>
                                <td class="col-span-2 text-body-sm text-fg-muted lg:hidden">{{ __('Cumulative') }} {{ rupiah($month['cumulative']) }} · {{ __('PPh Final estimate') }} {{ rupiah($month['pph']) }}</td>
                                <td class="r max-lg:hidden">{{ rupiah($month['cumulative']) }}</td>
                                <td class="r max-lg:hidden">{{ rupiah($month['pph']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif
    @endif
</div>
