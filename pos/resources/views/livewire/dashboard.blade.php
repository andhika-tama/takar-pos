<div class="flex flex-col gap-6 lg:gap-8">
    <x-page-head :title="__('Home')" />

    {{-- Notices slot: what needs action (Tasks 33, 37). Empty when nothing does; no "all good" banner. --}}
    <section id="notices" aria-label="{{ __('Needs attention') }}" class="flex flex-col gap-2 empty:hidden">@foreach ($notices as $notice)
        <div wire:key="notice-{{ $loop->index }}"
            class="flex items-start gap-2 rounded-md p-3 text-body {{ $notice['tone'] === 'danger' ? 'bg-danger-subtle text-danger' : 'bg-warning-subtle text-warning' }}">
            @if ($notice['tone'] === 'danger')
                <x-icon.circle-x class="mt-0.5 size-5 shrink-0" />
            @else
                <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />
            @endif
            <p class="flex-1">{{ $notice['text'] }}</p>
            <a href="{{ $notice['href'] }}" class="text-label underline underline-offset-4">{{ $notice['action'] }}</a>
        </div>
    @endforeach</section>

    <section aria-labelledby="kpi-title" class="flex flex-col gap-3">
        <div>
            <h2 id="kpi-title" class="text-title">{{ __('Omzet') }}</h2>
            <p class="text-body-sm text-fg-muted">{{ __('Figures are net of voids and returns and exclude tax.') }}</p>
        </div>
        {{-- Every tile takes the full width on phones (the one count has no short partner to share a row with); 2 per row from 1024 px, 4 from 1536 px (a quarter tile at 1024 px is 143 px, too narrow for "Rp1.500.000" at text-money-lg). --}}
        <dl class="grid gap-3 lg:grid-cols-2 2xl:grid-cols-4">
            @foreach ($kpis as $kpi)
                <div wire:key="kpi-{{ $loop->index }}" class="rounded-lg bg-surface p-4">
                    <dt class="text-body-sm text-fg-muted">{{ $kpi['label'] }}</dt>
                    <dd class="text-money-lg tabular-nums">{{ $kpi['money'] ? rupiah($kpi['amount']) : angka($kpi['amount']) }}</dd>
                    {{-- The comparison is never green or red (DESIGN.md KPI tile). --}}
                    <dd class="flex items-center gap-1 text-body-sm text-fg tabular-nums">
                        @if ($kpi['trend'] === 'up')
                            <x-icon.trending-up class="size-4 shrink-0" /><span class="sr-only">{{ __('Up') }}</span>
                        @elseif ($kpi['trend'] === 'down')
                            <x-icon.trending-down class="size-4 shrink-0" /><span class="sr-only">{{ __('Down') }}</span>
                        @endif
                        {{ $kpi['comparison'] }}
                    </dd>
                </div>
            @endforeach
        </dl>
    </section>

    <section aria-labelledby="chart-title" class="flex flex-col gap-3 rounded-lg bg-surface p-4">
        <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
            <div>
                <h2 id="chart-title" class="text-title">{{ __('Omzet per period') }}</h2>
                <p class="text-body-sm text-fg-muted">{{ $window }}</p>
            </div>
            <div role="group" aria-label="{{ __('Group by') }}" class="grid grid-cols-3 overflow-hidden rounded-md border border-line-strong lg:w-80">
                @foreach (['day' => __('Day'), 'week' => __('Week'), 'month' => __('Month')] as $value => $label)
                    <button type="button" wire:key="grain-{{ $value }}" wire:click="$set('grain', '{{ $value }}')" aria-pressed="{{ $grain === $value ? 'true' : 'false' }}"
                        class="h-12 text-label focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary {{ $grain === $value ? 'bg-primary text-on-primary' : 'bg-surface text-fg' }}">{{ $label }}</button>
                @endforeach
            </div>
        </div>

        {{-- Inline SVG (DESIGN.md revenue chart): bars for this window, the previous window as a dashed line. Heights are
             thousandths computed on the server. Transparent buttons over each bar show its full value in the fixed line. --}}
        @php($last = $bars[array_key_last($bars)]['text'])
        <div wire:key="chart-{{ $grain }}" x-data="{ picked: @js($last) }" class="flex flex-col gap-2">
            <p class="text-body-sm tabular-nums" aria-live="polite" x-text="picked">{{ $last }}</p>
            <div class="relative h-40 border-b border-line-strong">
                <svg viewBox="0 0 {{ count($bars) * 100 }} 1000" preserveAspectRatio="none" role="img" aria-labelledby="chart-svg-title chart-svg-desc"
                    class="absolute inset-0 size-full overflow-visible">
                    <title id="chart-svg-title">{{ __('Omzet per period') }} · {{ $window }}</title>
                    <desc id="chart-svg-desc">{{ __('Bars are this period; the dashed line is the previous period. Every value is listed under Show the numbers.') }}</desc>
                    @foreach ($bars as $bar)
                        <rect wire:key="svg-bar-{{ $loop->index }}" x="{{ $loop->index * 100 + 15 }}" y="{{ 1000 - $bar['bar'] }}" width="70" height="{{ $bar['bar'] }}" class="fill-primary" />
                    @endforeach
                    <polyline points="{{ collect($bars)->map(fn ($bar, $i) => ($i * 100 + 50).','.(1000 - $bar['line']))->implode(' ') }}"
                        class="fill-none stroke-fg-muted" stroke-width="2" stroke-dasharray="6 4" vector-effect="non-scaling-stroke" />
                </svg>
                <div class="absolute inset-0 flex">
                    @foreach ($bars as $bar)
                        <button type="button" wire:key="bar-{{ $loop->index }}" x-on:click="picked = @js($bar['text'])" aria-label="{{ $bar['text'] }}"
                            class="h-full flex-1 focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary"></button>
                    @endforeach
                </div>
            </div>
            <div class="flex text-body-sm text-fg-muted lg:text-caption" aria-hidden="true">
                @foreach ($bars as $bar)
                    <span wire:key="axis-{{ $loop->index }}" class="flex-1 truncate text-center">{{ $bar['short'] }}</span>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-4 text-body-sm text-fg-muted">
                <span class="inline-flex items-center gap-2"><span class="size-3 bg-primary"></span>{{ __('This period') }}</span>
                <span class="inline-flex items-center gap-2"><span class="w-6 border-t-2 border-dashed border-fg-muted"></span>{{ __('Previous period') }}</span>
            </div>
        </div>

        <details>
            <summary class="flex h-12 cursor-pointer items-center text-label text-primary">{{ __('Show the numbers') }}</summary>
            <ul class="divide-y divide-line">
                @foreach ($bars as $bar)
                    <li wire:key="row-{{ $loop->index }}" class="py-2 text-body tabular-nums">{{ $bar['text'] }}</li>
                @endforeach
            </ul>
        </details>
    </section>

    <div class="grid gap-6 lg:grid-cols-2">
        <section aria-labelledby="top-title" class="flex flex-col gap-3 rounded-lg bg-surface p-4">
            <div>
                <h2 id="top-title" class="text-title">{{ __('Top 10 products') }}</h2>
                <p class="text-body-sm text-fg-muted">{{ $window }}</p>
            </div>
            @forelse ($top as $row)
                <div wire:key="top-{{ $row['product_id'] }}" class="flex flex-col gap-1">
                    <div class="flex items-baseline justify-between gap-3">
                        <span class="text-label">{{ $row['name'] }}
                            @if (isset($lowMargin[$row['product_id']]))
                                <span class="ml-1 inline-flex items-center gap-1 rounded-sm bg-warning-subtle px-2 py-0.5 text-body-sm text-warning"><x-icon.triangle-alert class="size-4" />{{ __('Low margin') }}</span>
                            @endif
                        </span>
                        <span class="text-money-sm tabular-nums">{{ rupiah($row['revenue']) }}</span>
                    </div>
                    <div class="h-2 bg-surface-muted" aria-hidden="true">
                        <div class="h-2 bg-primary" style="width: {{ intdiv($row['revenue'] * 100, max(1, $top[0]['revenue'])) }}%"></div>
                    </div>
                    <span class="text-body-sm text-fg-muted tabular-nums">{{ __(':count sold (base units)', ['count' => angka($row['quantity'])]) }}</span>
                </div>
            @empty
                <p class="text-body text-fg-muted">{{ __('No sales in this period yet.') }}</p>
            @endforelse
        </section>

        <section aria-labelledby="heat-title" class="flex flex-col gap-3 rounded-lg bg-surface p-4">
            <div>
                <h2 id="heat-title" class="text-title">{{ __('Sales by hour') }}</h2>
                <p class="text-body-sm text-fg-muted">{{ __('Number of sales, shop time') }} · {{ $window }}</p>
            </div>
            @if ($heatRows === [])
                <p class="text-body text-fg-muted">{{ __('No sales in this period yet.') }}</p>
            @else
                <table class="w-full table-fixed border-separate border-spacing-0.5 text-center text-body-sm tabular-nums">
                    <thead>
                        <tr>
                            <th scope="col" class="w-12 text-left text-fg-muted">{{ __('Hour') }}</th>
                            @foreach ($weekdays as $day)
                                <th scope="col" wire:key="weekday-{{ $loop->index }}" class="text-fg-muted">{{ $day }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($heatRows as $hour => $cells)
                            <tr wire:key="hour-{{ $hour }}">
                                <th scope="row" class="text-left text-fg-muted">{{ str_pad((string) $hour, 2, '0', STR_PAD_LEFT) }}.00</th>
                                @foreach ($cells as $weekday => $cell)
                                    <td wire:key="cell-{{ $hour }}-{{ $weekday }}" class="h-8 rounded-none {{ $cell['class'] }}">{{ $cell['count'] }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="flex flex-wrap items-center gap-2 text-body-sm">
                    <span class="text-fg-muted">{{ __('Legend') }}</span>
                    @foreach ($heatLegend as $step)
                        <span wire:key="legend-{{ $loop->index }}" class="inline-flex h-8 min-w-8 items-center justify-center px-2 tabular-nums {{ $step['class'] }}">{{ $step['range'] }}</span>
                    @endforeach
                </div>
            @endif
        </section>
    </div>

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

    {{-- OPS-3: the last good backup. With none, the notices slot already says so. --}}
    @if ($lastBackupAt)
        <p class="text-body-sm text-fg-muted tabular-nums">
            {{ __('Last backup: :time', ['time' => waktu($lastBackupAt, $timeZone)]) }}
            · <a href="{{ route('data') }}" class="inline-flex min-h-11 items-center text-primary underline underline-offset-4">{{ __('Data & backups') }}</a>
        </p>
    @endif
</div>
