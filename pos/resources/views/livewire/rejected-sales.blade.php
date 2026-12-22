{{-- The typed notes live here, not in the cards: a filter or page change removes the cards. --}}
<div class="flex flex-col gap-4 lg:gap-6" x-data="{ notes: {} }">
    <x-page-head :title="__('Sales')" />

    <x-banner>
        {!! __('These offline sales were :refused and are in neither the history nor the reports. The Kasir may already have the money. Check with the Kasir, then mark them handled.', ['refused' => '<b>'.e(__('refused by the server')).'</b>']) !!}
    </x-banner>

    <div role="group" aria-label="{{ __('Filter') }}" class="tk-seg self-stretch">
        @foreach ([0 => __('Not handled'), 1 => __('Already handled')] as $value => $label)
            <button type="button" class="max-lg:flex-1" wire:key="show-{{ $value }}" wire:click="$set('resolved', {{ $value ? 'true' : 'false' }})"
                aria-pressed="{{ (int) $resolved === $value ? 'true' : 'false' }}">{{ $label }} · {{ angka($counts[$value]) }}</button>
        @endforeach
    </div>

    @if ($rejections->isEmpty())
        <x-empty icon="circle-check" :title="$resolved ? __('No handled rejected sales yet.') : __('No rejected sales.')" />
    @else
        <ul class="flex flex-col gap-4">
            @foreach ($rejections as $row)
                @php($summary = $summaries[$row->id])
                <li wire:key="rejected-{{ $row->id }}" class="tk-card overflow-hidden">
                    <div class="flex flex-wrap items-center gap-3 px-4 py-4 lg:px-5">
                        <span class="tk-attn__icon tk-attn__icon--danger"><x-icon.circle-x class="ic-sm" /></span>
                        <div class="min-w-55 flex-1">
                            <h2 class="tk-card__title">{{ collect([__('Offline sale'), $summary['soldAt'] ? waktu($summary['soldAt'], $timeZone) : null, $summary['total'] !== null ? rupiah($summary['total']) : null])->filter()->implode(' · ') }}</h2>
                            <p class="text-body-sm text-fg-muted">
                                {{ collect([
                                    $row->device?->label ?? __('Unknown device'),
                                    $summary['cashier'],
                                    __(':count items', ['count' => angka($summary['count'])]),
                                    $summary['method'],
                                    __('refused :time', ['time' => waktu($row->received_at, $timeZone)]),
                                ])->filter()->implode(' · ') }}
                            </p>
                            <p class="mt-1 text-body-sm font-semibold text-danger">{{ __($messages[$row->reason_code] ?? $row->reason_code) }}</p>
                        </div>
                        <span class="tk-badge tk-badge--danger"><x-icon.circle-x class="ic-xs" />{{ __('Rejected') }}</span>
                    </div>

                    @if ($summary['items'])
                        <table class="tk-table max-lg:block">
                            <thead class="sr-only lg:not-sr-only">
                                <tr>
                                    <th scope="col">{{ __('Product') }}</th>
                                    <th scope="col">{{ __('Quantity') }}</th>
                                    <th scope="col" class="r">{{ __('Subtotal') }}</th>
                                </tr>
                            </thead>
                            <tbody class="max-lg:block">
                                @foreach ($summary['items'] as $item)
                                    <tr wire:key="rejected-{{ $row->id }}-{{ $loop->index }}" class="flex flex-wrap items-baseline gap-x-3 border-line px-4 py-3 max-lg:border-t lg:table-row lg:p-0">
                                        <td class="font-semibold max-lg:w-full max-lg:border-0 max-lg:p-0">{{ $item['name'] }}</td>
                                        <td class="max-lg:border-0 max-lg:p-0">{{ $item['quantity'] }}</td>
                                        <td class="r max-lg:ml-auto max-lg:border-0 max-lg:p-0">{{ $item['subtotal'] === null ? '—' : angka($item['subtotal']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif

                    <div class="flex flex-wrap items-end gap-3 border-t border-line bg-canvas px-4 py-4 lg:px-5">
                        @if ($row->resolution)
                            <div class="text-body-sm">
                                <p class="flex items-start gap-2 text-success"><x-icon.circle-check class="ic-xs mt-0.5" />{{ __('Handled by :name, :time.', ['name' => $row->resolution->resolvedBy->name, 'time' => waktu($row->resolution->resolved_at, $timeZone)]) }}</p>
                                @if ($row->resolution->note)
                                    <p class="text-fg-muted">{{ __('Note') }}: {{ $row->resolution->note }}</p>
                                @endif
                            </div>
                        @else
                            <div class="min-w-70 flex-1">
                                <x-field :name="'note-'.$row->id" :label="__('Note (optional)')" :placeholder="__('e.g. money received, stock fixed with a count')" x-model="notes[{{ $row->id }}]" maxlength="200" autocomplete="off" />
                            </div>
                            {{-- One primary per screen: the newest open card. --}}
                            <button type="button" @click="$wire.note = notes[{{ $row->id }}] ?? ''; $wire.confirmResolve({{ $row->id }})"
                                class="tk-btn max-lg:w-full {{ $loop->first ? 'tk-btn--primary' : 'tk-btn--secondary' }}">
                                <x-icon.check class="ic-sm" />{{ __('Mark it handled') }}
                            </button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>

        {{ $rejections->links('partials.pagination') }}
    @endif

    @if ($confirmingId)
        {{-- Final, not destructive: the rejection stays on record; it only leaves the open list and the counts. --}}
        <x-confirm-sheet :title="__('Mark this rejected sale as handled?')" :confirm="__('Mark it handled')" :action="'resolve('.$confirmingId.')'" :danger="false">
            <div class="flex flex-col gap-3">
                <p>{{ __('It leaves this list and the counts on the dashboard and the closing, and stays on record. This cannot be undone.') }}</p>
                @if (trim($note) !== '')
                    <p>{{ __('Note') }}: {{ $note }}</p>
                @endif
                @error('note')
                    <p role="alert" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                @enderror
            </div>
        </x-confirm-sheet>
    @endif
</div>
