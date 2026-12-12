<div class="flex flex-col gap-6 lg:gap-8">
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
        {{-- Money KPIs take the full width on phones; 3 in a row from 1024 px. --}}
        <dl class="grid gap-3 lg:grid-cols-3">
            @foreach ($kpis as $label => $amount)
                <div wire:key="kpi-{{ $loop->index }}" class="rounded-lg bg-surface p-4">
                    <dt class="text-body-sm text-fg-muted">{{ $label }}</dt>
                    <dd class="text-money-lg tabular-nums">{{ rupiah($amount) }}</dd>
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

        {{-- Bars are CSS heights (integer percent of the highest, computed on the server). Tapping a bar shows its full value in the fixed line. --}}
        <div wire:key="chart-{{ $grain }}" x-data="{ picked: @js(end($bars)['text']) }" class="flex flex-col gap-2">
            <p class="text-body-sm tabular-nums" aria-live="polite" x-text="picked">{{ end($bars)['text'] }}</p>
            <div class="flex h-40 items-end gap-2 border-b border-line-strong">
                @foreach ($bars as $bar)
                    <button type="button" wire:key="bar-{{ $loop->index }}" x-on:click="picked = @js($bar['text'])" aria-label="{{ $bar['text'] }}"
                        class="flex h-full flex-1 items-end focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary">
                        <span class="w-full bg-primary" style="height: {{ $bar['percent'] }}%"></span>
                    </button>
                @endforeach
            </div>
            <div class="flex gap-2 text-body-sm text-fg-muted lg:text-caption" aria-hidden="true">
                @foreach ($bars as $bar)
                    <span wire:key="axis-{{ $loop->index }}" class="flex-1 truncate text-center">{{ $bar['short'] }}</span>
                @endforeach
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
                        <span class="text-label">{{ $row['name'] }}</span>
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
</div>
