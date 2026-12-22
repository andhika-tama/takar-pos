<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')" />

    <x-banner>{{ __('An offline sale sold more than the recorded stock, so stock stopped at zero.') }} <b>{{ __('Count the goods on the shelf') }}</b> {{ __('and enter the real number to close the gap.') }}</x-banner>

    @if ($open->isEmpty())
        <p class="flex items-start gap-2 rounded-md bg-surface-muted p-3 text-body text-fg">
            <x-icon.circle-check class="mt-0.5 size-5 shrink-0" />{{ __('No open stock gaps.') }}
        </p>
    @else
        <ul class="flex flex-col gap-4">
            @foreach ($open as $gap)
                @php($unit = $gap->product->units->first()->name)
                <li wire:key="gap-{{ $gap->id }}" class="tk-card overflow-hidden">
                    <div class="flex flex-wrap items-center gap-4 px-5 py-4">
                        <span class="tk-attn__icon tk-attn__icon--warning"><x-icon.triangle-alert class="ic-sm" /></span>
                        <div class="min-w-55 flex-1">
                            <h2 class="tk-card__title">{{ $gap->product->name }}</h2>
                            <p class="text-body-sm text-fg-muted">
                                {{ __('From offline sale') }}
                                <a href="{{ route('sales.show', $gap->sale_id) }}" class="inline-flex min-h-11 items-center text-primary underline underline-offset-4">{{ $gap->sale->number }}</a>
                                · {{ $gap->device->label }} · {{ waktu($gap->created_at, $timeZone) }}
                            </p>
                        </div>
                        <div class="sm:text-right">
                            <p class="font-bold text-warning">{{ __('Short by :count :unit', ['count' => angka($gap->quantity_short), 'unit' => $unit]) }}</p>
                            <p class="text-body-sm text-fg-muted">{{ __('On hand now: :count :unit', ['count' => angka($gap->product->stock_on_hand), 'unit' => $unit]) }}</p>
                        </div>
                    </div>

                    <form wire:submit="close({{ $gap->id }})" class="flex flex-col gap-3 border-t border-line bg-canvas px-5 pt-3.5 pb-4.5 lg:flex-row lg:items-end">
                        <div class="lg:w-55">
                            <x-field :name="'counted.'.$gap->id" :label="__('Counted stock, in :unit', ['unit' => $unit])" wire:model="counted.{{ $gap->id }}" :placeholder="__('count on the shelf')" inputmode="numeric" autocomplete="off" />
                        </div>
                        <div class="min-w-0 lg:flex-1">
                            <x-field :name="'reasons.'.$gap->id" :label="__('Reason')" wire:model="reasons.{{ $gap->id }}" :placeholder="__('e.g. old stock was never recorded')" autocomplete="off" />
                        </div>
                        {{-- One primary per screen: the oldest open gap. --}}
                        <button type="submit" class="tk-btn {{ $loop->first ? 'tk-btn--primary' : 'tk-btn--secondary' }}">{{ __('Close gap') }}</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($closed->isNotEmpty())
        <section class="tk-card overflow-hidden">
            <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Closed gaps') }}</h2></div>
            <table class="tk-table max-lg:block">
                <thead class="max-lg:hidden">
                    <tr>
                        <th scope="col">{{ __('Product') }}</th>
                        <th scope="col">{{ __('Closed') }}</th>
                        <th scope="col">{{ __('Counted stock') }}</th>
                        <th scope="col">{{ __('By') }}</th>
                    </tr>
                </thead>
                <tbody class="max-lg:block">
                    @foreach ($closed as $gap)
                        @php($unit = $gap->product->units->first()->name)
                        <tr wire:key="closed-{{ $gap->id }}" class="max-lg:grid max-lg:grid-cols-[minmax(0,1fr)_auto] max-lg:gap-x-3 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-2.5 *:max-lg:border-0 *:max-lg:p-0">
                            <td class="max-lg:col-span-2">
                                <span class="block font-semibold">{{ $gap->product->name }}</span>
                                <span class="text-body-sm text-fg-muted">
                                    {{ __('Short by :count :unit', ['count' => angka($gap->quantity_short), 'unit' => $unit]) }} ·
                                    <a href="{{ route('sales.show', $gap->sale_id) }}" class="inline-flex min-h-11 items-center text-primary underline underline-offset-4">{{ $gap->sale->number }}</a>
                                    · {{ $gap->device->label }}
                                </span>
                            </td>
                            <td class="max-lg:text-body-sm max-lg:text-fg-muted">{{ waktu($gap->closed_at, $timeZone) }}</td>
                            <td class="max-lg:text-right"><span class="lg:hidden">{{ __('Counted: :count', ['count' => angka($gap->counted_stock).' '.$unit]) }}</span><span class="max-lg:hidden">{{ angka($gap->counted_stock) }} {{ $unit }}</span></td>
                            <td class="max-lg:text-body-sm max-lg:text-fg-muted">{{ $gap->closedBy->name }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
        {{ $closed->links('partials.pagination') }}
    @endif
</div>
