{{-- RPT-1: omzet per day, week or month against the previous window, and every number. --}}
<section aria-labelledby="chart-title" class="tk-card flex flex-col gap-3 p-4 lg:p-5">
    <div>
        <h2 id="chart-title" class="tk-card__title">{{ __('Omzet per period') }}</h2>
        <p class="text-body-sm text-fg-muted">{{ $window }}</p>
    </div>

    {{-- Inline SVG (DESIGN.md revenue chart): bars for this window, the previous window as a dashed line. Heights are
         thousandths computed on the server. Transparent buttons over each bar show its full value in the fixed line. --}}
    @php($last = $bars[array_key_last($bars)]['text'])
    {{-- x-data stays constant: a reply must not reset the picked bar. The default follows the server in data-last. --}}
    <div wire:key="chart-{{ $grain }}" x-data="{ picked: null }" class="flex flex-col gap-2">
        <p class="text-body-sm tabular-nums" aria-live="polite" data-last="{{ $last }}" x-text="picked ?? $el.dataset.last">{{ $last }}</p>
        <div class="relative h-40 border-b border-line-strong">
            <svg viewBox="0 0 {{ count($bars) * 100 }} 1000" preserveAspectRatio="none" role="img" aria-labelledby="chart-svg-title chart-svg-desc"
                class="absolute inset-0 size-full overflow-visible">
                <title id="chart-svg-title">{{ __('Omzet per period') }} · {{ $window }}</title>
                <desc id="chart-svg-desc">{{ __('Bars are this period; the dashed line is the previous period. Every value is listed under Show the numbers.') }}</desc>
                @foreach ($bars as $bar)
                    <rect wire:key="svg-bar-{{ $loop->index }}" x="{{ $loop->index * 100 + 15 }}" y="{{ 1000 - $bar['bar'] }}" width="70" height="{{ $bar['bar'] }}" class="fill-primary" />
                @endforeach
                <polyline points="{{ collect($bars)->map(fn ($bar, $i) => ($i * 100 + 50).','.(1000 - $bar['line']))->implode(' ') }}"
                    class="fill-none stroke-chart-prev" stroke-width="2" stroke-dasharray="6 4" vector-effect="non-scaling-stroke" />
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
            <span class="inline-flex items-center gap-2"><span class="w-6 border-t-2 border-dashed border-chart-prev"></span>{{ __('Previous period') }}</span>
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
