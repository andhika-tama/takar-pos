{{-- Rows that need no quantity: name, the reason, then forecast, 4-week average, method and supplier (RST-2, RST-4). --}}
<ul class="divide-y divide-line">
    @foreach ($rows as $row)
        <li wire:key="result-{{ $row['id'] }}" class="flex flex-col gap-1 px-5 py-3">
            <p class="flex flex-wrap items-center gap-2 font-semibold">
                {{ $row['name'] }}
                @if ($row['status'] === 'insufficient_data')
                    <span class="tk-badge tk-badge--neutral"><x-icon.info class="ic-xs" />{{ __('Not enough data') }}</span>
                @elseif ($row['status'] === 'missing_lead_time')
                    <span class="tk-badge tk-badge--warning"><x-icon.triangle-alert class="ic-xs" />{{ __('No lead time') }}</span>
                @endif
            </p>
            <p class="text-body-sm">{{ $row['reason'] }}</p>
            <p class="text-body-sm text-fg-muted">{{ implode(' · ', array_filter([$row['forecast'], $row['baseline'], $row['method'], $row['supplier']])) }}</p>
        </li>
    @endforeach
</ul>
