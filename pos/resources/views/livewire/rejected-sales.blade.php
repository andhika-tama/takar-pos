<div class="flex flex-col gap-4">
    <p class="text-body text-fg-muted">{{ __('These offline sales were refused and are not in the sales list. Follow up with the Kasir by hand.') }}</p>

    @if ($rejections->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No rejected sales.') }}</p>
    @else
        <ul class="divide-y divide-line bg-surface">
            @foreach ($rejections as $row)
                @php($summary = $summaries[$row->id])
                <li wire:key="rejected-{{ $row->id }}" class="flex flex-col gap-1 px-4 py-3">
                    <p class="flex items-start gap-2 text-label text-danger">
                        <x-icon.circle-x class="mt-0.5 size-5 shrink-0" />{{ __($messages[$row->reason_code] ?? $row->reason_code) }}
                    </p>
                    <p class="text-body-sm text-fg-muted tabular-nums">
                        {{ waktu($row->received_at, $timeZone) }} · {{ $row->device?->label ?? __('Unknown device') }}@if ($summary['cashier']) · {{ $summary['cashier'] }}@endif
                    </p>
                    <p class="text-body tabular-nums">
                        {{ __(':count lines', ['count' => $summary['lineCount']]) }}{{ collect([$summary['total'] !== null ? rupiah($summary['total']) : null, $summary['method']])->filter()->map(fn ($part) => ' · '.$part)->implode('') }}
                    </p>
                    @if ($summary['items'])
                        <ul class="text-body-sm text-fg-muted tabular-nums">
                            @foreach ($summary['items'] as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ul>

        {{ $rejections->links('partials.pagination') }}
    @endif
</div>
