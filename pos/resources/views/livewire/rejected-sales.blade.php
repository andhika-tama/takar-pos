<div class="flex flex-col gap-4">
    <x-page-head :title="__('Sales')" />

    <p class="text-body text-fg-muted">{{ __('These offline sales were refused and are not in the sales list. Follow up with the Kasir by hand.') }}</p>

    <div role="group" aria-label="{{ __('Show') }}" class="grid grid-cols-2 overflow-hidden rounded-md border border-line-strong lg:w-96">
        @foreach ([0 => __('Not handled'), 1 => __('Handled')] as $value => $label)
            <button type="button" wire:key="show-{{ $value }}" wire:click="$set('resolved', {{ $value ? 'true' : 'false' }})" aria-pressed="{{ (int) $resolved === $value ? 'true' : 'false' }}"
                class="h-12 text-label focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary {{ (int) $resolved === $value ? 'bg-primary text-on-primary' : 'bg-surface text-fg' }}">{{ $label }}</button>
        @endforeach
    </div>

    @if ($rejections->isEmpty())
        <p class="text-body text-fg-muted">{{ $resolved ? __('No handled rejected sales yet.') : __('No rejected sales.') }}</p>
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
                    @if ($row->resolution)
                        <p class="flex items-start gap-2 text-body-sm text-success tabular-nums">
                            <x-icon.circle-check class="mt-0.5 size-4 shrink-0" />{{ __('Handled by :name, :time.', ['name' => $row->resolution->resolvedBy->name, 'time' => waktu($row->resolution->resolved_at, $timeZone)]) }}
                        </p>
                        @if ($row->resolution->note)
                            <p class="text-body-sm text-fg-muted">{{ __('Note') }}: {{ $row->resolution->note }}</p>
                        @endif
                    @else
                        <button type="button" wire:click="confirmResolve({{ $row->id }})"
                            class="mt-2 inline-flex h-12 items-center gap-2 self-start rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary">
                            <x-icon.circle-check class="size-5" />{{ __('Mark as handled') }}
                        </button>
                    @endif
                </li>
            @endforeach
        </ul>

        {{ $rejections->links('partials.pagination') }}
    @endif

    @if ($confirmingId)
        {{-- Final, not destructive: the rejection stays on record; it only leaves the open list and the counts. --}}
        <x-confirm-sheet :title="__('Mark this rejected sale as handled?')" :confirm="__('Mark as handled')" :action="'resolve('.$confirmingId.')'" :danger="false">
            <div class="flex flex-col gap-3">
                <p>{{ __('It leaves this list and the counts on the dashboard and the closing, and stays on record. This cannot be undone.') }}</p>
                <x-field name="note" :label="__('Note (optional)')" wire:model="note" maxlength="200" autocomplete="off" />
            </div>
        </x-confirm-sheet>
    @endif
</div>
