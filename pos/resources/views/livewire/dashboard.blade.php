<div class="flex flex-col gap-4 lg:gap-6">
    <x-page-head :title="$greeting" :sub="__(':date · data up to :time', ['date' => $today, 'time' => $time])">
        <x-slot:actions>
            <div class="hidden gap-2.5 lg:flex">
                <a href="{{ route('exports.sales') }}" class="tk-btn tk-btn--secondary"><x-icon.download class="ic-sm" />{{ __('Download report') }}</a>
                <a href="{{ route('closing') }}" class="tk-btn tk-btn--primary"><x-icon.wallet class="ic-sm" />{{ __('Day closing') }}</a>
            </div>
        </x-slot:actions>
    </x-page-head>

    @php
        [$omzet, , $month, $count] = $kpis;
        $week = $kpis[1];
        // Written out, so periksa.mjs can check each class exists.
        $tones = ['danger' => 'tk-attn__icon--danger', 'warning' => 'tk-attn__icon--warning', 'primary' => 'tk-attn__icon--primary', 'neutral' => 'tk-attn__icon--neutral'];
    @endphp
    <div class="grid grid-cols-2 gap-3 lg:gap-4 xl:grid-cols-4">
        <x-stat hero class="col-span-2 max-lg:[&_.tk-stat\_\_value]:text-[32px] max-lg:[&_.tk-stat\_\_value]:leading-[38px] lg:col-span-1" :label="$omzet['label']" :value="rupiah($omzet['amount'])">
            @if ($omzet['trend'] === 'up')
                <x-icon.trending-up class="ic-xs" /><span class="sr-only">{{ __('Up') }}</span>
            @elseif ($omzet['trend'] === 'down')
                <x-icon.trending-down class="ic-xs" /><span class="sr-only">{{ __('Down') }}</span>
            @endif
            {{ $omzet['comparison'] }}
        </x-stat>
        <x-stat class="max-lg:p-4 max-lg:[&_.tk-stat\_\_value]:text-title" :label="__('Gross profit')" :value="$profit['margin'] < 0 ? __('Loss :amount', ['amount' => rupiah(-$profit['margin'])]) : rupiah($profit['margin'])">
            @include('livewire.reports.change-badge', ['change' => $profit['change']])
            @if ($profit['percent'] !== null)
                <span class="max-lg:hidden">{{ __('margin :percent%', ['percent' => $profit['percent']]) }}</span>
            @endif
        </x-stat>
        <x-stat class="max-lg:p-4 max-lg:[&_.tk-stat\_\_value]:text-title" :label="$count['label']" :value="angka($count['amount'])">
            @include('livewire.reports.change-badge', ['change' => $count['change']])
            @if ($count['amount'] > 0)
                <span class="max-lg:hidden">{{ __('average :amount', ['amount' => rupiah(intdiv($omzet['amount'] * 2 + $count['amount'], $count['amount'] * 2))]) }}</span>
            @endif
        </x-stat>
        <x-stat class="max-lg:hidden" :label="$month['label']" :value="rupiah($month['amount'])">
            {{ __('this week :amount', ['amount' => rupiah($week['amount'])]) }}
        </x-stat>
    </div>

    {{-- One column below 1280 px, with what needs action first; two columns above it. --}}
    <div class="flex flex-col gap-4 xl:grid xl:grid-cols-2 xl:items-start">
        <div class="contents xl:flex xl:flex-col xl:gap-4">
            <section class="tk-card order-2" aria-labelledby="week-title">
                <div class="tk-card__head flex-wrap max-lg:px-4 max-lg:pt-3.5">
                    <h2 id="week-title" class="tk-card__title">{{ match ($grain) { 'day' => __('Omzet, 7 days'), 'week' => __('Omzet, 6 weeks'), 'month' => __('Omzet, 6 months') } }}</h2>
                    <span class="text-body-sm text-fg-muted lg:hidden">{{ __('average :amount', ['amount' => $average]) }}</span>
                    <div class="tk-seg max-lg:hidden" role="group" aria-label="{{ __('Group by') }}">
                        @foreach (['day' => __('Day'), 'week' => __('Week'), 'month' => __('Month')] as $value => $label)
                            <button type="button" wire:key="seg-{{ $value }}" wire:click="$set('grain', '{{ $value }}')" aria-pressed="{{ $grain === $value ? 'true' : 'false' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
                <div class="lg:px-5 lg:pt-2 lg:pb-5">
                    <div class="tk-bars h-32 gap-3 max-lg:px-4 max-lg:pt-2 max-lg:pb-4 lg:h-[190px] lg:gap-2.5" role="img" aria-label="{{ implode('; ', array_column($columns, 'text')) }}">
                        @foreach ($columns as $column)
                            <div class="tk-bars__col" wire:key="col-{{ $grain }}-{{ $loop->index }}">
                                <span class="text-caption font-bold whitespace-nowrap max-lg:hidden {{ $column['current'] ? 'text-primary-strong' : '' }}">{{ $column['short'] }}</span>
                                <div class="tk-bars__bar h-[calc(var(--share)*80px)] lg:h-[calc(var(--share)*146px)] {{ $column['current'] ? 'tk-bars__bar--today' : '' }}" style="--share: {{ $column['share'] }}"></div>
                                <span class="tk-bars__lbl lg:hidden">{{ $column['letter'] }}</span>
                                <span class="tk-bars__lbl whitespace-nowrap max-lg:hidden {{ $column['current'] ? 'text-fg' : '' }}">{{ $column['label'] }}</span>
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-3.5 text-body-sm text-fg-muted max-lg:hidden">{{ __('Figures are net of voids and returns and exclude tax.') }} {{ __('Today is counted up to :time.', ['time' => $time]) }}</p>
                </div>
            </section>

            <section class="tk-card order-3" aria-labelledby="hours-title">
                <div class="tk-card__head max-lg:px-4 max-lg:pt-3.5">
                    <h2 id="hours-title" class="tk-card__title">{{ __('Busy hours today') }}</h2>
                    <span class="text-body-sm text-fg-muted">{{ __('number = sales') }}</span>
                </div>
                @php($peak = max(1, ...$hours))
                <ol class="flex gap-1 overflow-x-auto px-4 pt-1 pb-4 lg:gap-1.5 lg:px-5 lg:pb-5">
                    @foreach ($hours as $hour => $sales)
                        <li class="flex min-w-4.5 flex-1 flex-col items-center gap-1.5" wire:key="busy-{{ $hour }}">
                            <span class="grid h-10 w-full place-items-center rounded-sm text-body-sm font-bold {{ match (true) {
                                $sales === 0 => 'bg-surface-muted',
                                $sales * 2 <= $peak => 'bg-heat-2 text-fg',
                                $sales * 4 <= $peak * 3 => 'bg-heat-3 text-fg',
                                default => 'bg-heat-4 text-on-primary',
                            } }}"><span aria-hidden="true">{{ $sales ?: '' }}</span><span class="sr-only">{{ __(':hour.00: :count sales', ['hour' => sprintf('%02d', $hour), 'count' => angka($sales)]) }}</span></span>
                            <span class="tk-bars__lbl" aria-hidden="true">{{ sprintf('%02d', $hour) }}</span>
                        </li>
                    @endforeach
                </ol>
            </section>
        </div>

        <div class="contents xl:flex xl:flex-col xl:gap-4">
            <section id="notices" class="tk-card order-1 overflow-hidden" aria-labelledby="notices-title">
                <div class="tk-card__head max-lg:px-4 max-lg:pt-3.5">
                    <h2 id="notices-title" class="tk-card__title">{{ __('Needs attention') }}</h2>
                    @if ($notices)
                        <span class="tk-count">{{ count($notices) }}</span>
                    @endif
                </div>
                @forelse ($notices as $notice)
                    <a href="{{ $notice['href'] }}" class="tk-attn max-lg:px-4 max-lg:py-3" wire:key="notice-{{ $loop->index }}">
                        <span class="tk-attn__icon {{ $tones[$notice['tone']] }}"><x-dynamic-component :component="'icon.'.$notice['icon']" class="ic-sm" /></span>
                        <span class="tk-attn__text">
                            <span class="tk-attn__title block">{{ $notice['text'] }}</span>
                            @if ($notice['sub'])
                                <span class="tk-attn__sub">{{ $notice['sub'] }}</span>
                            @endif
                        </span>
                        <x-icon.chevron-right class="ic-sm text-fg-muted" />
                    </a>
                @empty
                    <p class="flex items-center gap-2 border-t border-line px-5 py-3.5"><x-icon.circle-check class="ic-sm text-success" />{{ __('All is well') }}</p>
                @endforelse
                {{-- OPS-3: the last good backup, always. --}}
                <p class="border-t border-line px-4 py-3 text-body-sm text-fg-muted lg:px-5">{{ $lastBackup ? __('Last backup: :time', ['time' => $lastBackup]) : __('No backup yet.') }}</p>
            </section>

            <section class="tk-card order-4 overflow-hidden" aria-labelledby="best-title">
                <div class="tk-card__head max-lg:px-4 max-lg:pt-3.5">
                    <h2 id="best-title" class="tk-card__title">{{ __('Best sellers today') }} <span class="text-body-sm font-semibold text-fg-muted">{{ __('by omzet') }}</span></h2>
                    <a href="{{ route('reports.omzet') }}" class="tk-btn tk-btn--ghost h-11">{{ __('See the report') }}</a>
                </div>
                <ol>
                    @forelse ($best as $row)
                        <li class="flex items-center gap-3 border-t border-line px-4 py-2.5 lg:px-5" wire:key="best-{{ $row['product_id'] }}">
                            <span class="w-5.5 font-extrabold text-fg-muted">{{ $loop->iteration }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-label">{{ $row['name'] }}</span>
                                <span class="flex flex-wrap items-center gap-2 text-body-sm text-fg-muted">
                                    {{ $row['sold'] }}
                                    @if (isset($lowMargin[$row['product_id']]))
                                        <span class="tk-badge tk-badge--warning"><x-icon.triangle-alert class="ic-xs" />{{ __('Low margin') }}</span>
                                    @endif
                                </span>
                            </span>
                            <span class="text-money-sm">{{ rupiah($row['revenue']) }}</span>
                        </li>
                    @empty
                        <li class="border-t border-line px-5 py-3.5 text-fg-muted">{{ __('No sales today yet.') }}</li>
                    @endforelse
                </ol>
            </section>
        </div>
    </div>

    @include('livewire.reports.period-compare')
    @include('livewire.reports.omzet-chart')
    <div class="grid gap-6 lg:grid-cols-2">
        @include('livewire.reports.top-products')
        @include('livewire.reports.hourly-heatmap')
    </div>
    @include('livewire.reports.margins')
</div>
