{{-- RPT-1: sales by weekday and hour. On Beranda until Laporan takes it (T4.13). --}}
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
