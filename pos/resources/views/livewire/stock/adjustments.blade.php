<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0 {{ $showForm ? 'hidden' : 'lg:hidden' }}">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Adjust stock') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    @php($unitName = $selected?->units->first()->name ?? 'pcs')
    <x-list-form form-first :open="$showForm" :title="__('Adjust stock')" class="xl:grid-cols-2">
        <x-product-search :capped="$capped" />

        <div class="flex flex-col gap-1.5">
            <x-select name="product_id" :label="__('Product')" wire:model.live="product_id">
                <option value="">{{ __('Choose a product') }}</option>
                @foreach ($products as $product)
                    <option value="{{ $product->id }}" wire:key="product-option-{{ $product->id }}">{{ $product->name }}</option>
                @endforeach
            </x-select>
            @if ($selected)
                <p class="text-[15px]">
                    {{ __('On hand now: :count :unit', ['count' => angka($selected->stock_on_hand), 'unit' => $unitName]) }}
                    @if ($breakdown = $selected->inUnits($selected->stock_on_hand))
                        ({{ $breakdown }})
                    @endif
                </p>
            @endif
        </div>

        {{-- Segmented control: a phone number keyboard often has no minus sign. --}}
        <div class="grid items-end gap-4 sm:grid-cols-[auto_minmax(0,1fr)]">
            <div class="tk-field">
                <span id="change-label" class="text-[15px] font-semibold">{{ __('Change') }}</span>
                <div class="tk-seg self-start" role="group" aria-labelledby="change-label">
                    <button type="button" wire:click="$set('direction', 'remove')" aria-pressed="{{ $direction === 'remove' ? 'true' : 'false' }}">{{ __('Remove') }}</button>
                    <button type="button" wire:click="$set('direction', 'add')" aria-pressed="{{ $direction === 'add' ? 'true' : 'false' }}">{{ __('Add') }}</button>
                </div>
            </div>
            <x-field name="quantity" :label="__('Quantity, in :unit', ['unit' => $unitName])" wire:model.live.blur="quantity" inputmode="numeric" autocomplete="off" />
        </div>

        @php($reasonError = $errors->has('note') ? null : $errors->first('reason'))
        <div class="tk-field">
            <span id="reason-label" class="text-[15px] font-semibold">{{ __('Reason') }}</span>
            <div class="flex flex-wrap gap-2" role="group" aria-labelledby="reason-label" @if ($reasonError) aria-describedby="reason-error" @endif>
                @foreach (\App\Livewire\Stock\Adjustments::REASONS as $value => $label)
                    <button type="button" wire:click="$set('chip', '{{ $value }}')" aria-pressed="{{ $chip === $value ? 'true' : 'false' }}" class="tk-chip">{{ __($label) }}</button>
                @endforeach
            </div>
            {{-- "Lainnya" without a note says so at the note field instead. --}}
            @if ($reasonError)
                <p id="reason-error" role="alert" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $reasonError }}</p>
            @endif
        </div>

        <x-field name="note" :label="$chip === 'other' ? __('Note') : __('Note (optional)')" wire:model="note" maxlength="200" autocomplete="off" :placeholder="__('e.g. torn pack, gnawed by rats')" />

        <x-slot:footer class="!justify-between">
            <span class="text-[15px] max-lg:order-first max-lg:w-full">
                @if ($after !== null && $after < 0)
                    <span class="text-danger">{{ __('More than the stock on hand.') }}</span>
                @elseif ($after !== null)
                    {{ __('Stock after:') }} <b>{{ angka($after) }} {{ $unitName }}</b>
                @endif
            </span>
            <button type="submit" class="tk-btn tk-btn--primary max-lg:flex-1">{{ __('Save adjustment') }}</button>
        </x-slot:footer>

        <x-slot:list>
            <section class="tk-card overflow-hidden">
                <div class="tk-card__head"><h2 class="tk-card__title">{{ __('Latest adjustments') }}</h2></div>
                @if ($adjustments->isEmpty())
                    <p class="px-5 pb-5 text-body text-fg-muted">{{ __('No adjustments yet.') }}</p>
                @else
                    <table class="tk-table max-lg:block">
                        <thead class="max-lg:hidden">
                            <tr>
                                <th scope="col">{{ __('When') }}</th>
                                <th scope="col">{{ __('Product') }}</th>
                                <th scope="col" class="r">{{ __('Change') }}</th>
                                <th scope="col">{{ __('By') }}</th>
                            </tr>
                        </thead>
                        <tbody class="max-lg:block">
                            @foreach ($adjustments as $adjustment)
                                <tr wire:key="adjustment-{{ $adjustment->id }}" class="max-lg:grid max-lg:grid-cols-[minmax(0,1fr)_auto] max-lg:items-center max-lg:gap-x-3 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-2.5 *:max-lg:border-0 *:max-lg:p-0">
                                    <td class="max-lg:order-3 max-lg:text-body-sm max-lg:text-fg-muted">{{ waktu($adjustment->created_at, $timeZone) }}</td>
                                    <td class="max-lg:order-1">
                                        <span class="block font-semibold">{{ $adjustment->product->name }}</span>
                                        <span class="text-body-sm text-fg-muted">{{ $adjustment->reason }}</span>
                                    </td>
                                    <td class="r max-lg:order-2">
                                        <b class="{{ $adjustment->quantity > 0 ? 'text-success' : 'text-danger' }}">{{ $adjustment->quantity > 0 ? '+' : '−' }}{{ angka(abs($adjustment->quantity)) }} {{ $adjustment->product->units->first()->name }}</b>
                                    </td>
                                    <td class="max-lg:order-4 max-lg:text-right max-lg:text-body-sm max-lg:text-fg-muted">{{ $adjustment->user->name }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>
        </x-slot:list>
    </x-list-form>
</div>
