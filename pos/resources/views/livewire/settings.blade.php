<form wire:submit="save" class="flex flex-col gap-4 lg:gap-6">
    <x-page-head :title="__('Settings')">
        <x-slot:actions>
            <button type="submit" class="tk-btn tk-btn--primary max-lg:hidden">{{ __('Save changes') }}</button>
        </x-slot:actions>
    </x-page-head>

    @if (session('saved'))
        {{-- On phones the save bar says it instead, next to the button. --}}
        <x-banner :tone="'success'" role="status" class="max-lg:hidden">{{ session('saved') }}</x-banner>
    @endif

    <div class="flex max-w-215 flex-col gap-4">
        <section class="tk-card overflow-hidden" aria-labelledby="shop-title">
            <div class="tk-card__head"><h2 id="shop-title" class="tk-card__title">{{ __('Shop') }}</h2></div>
            <div class="grid grid-cols-1 items-start gap-4 px-5 pt-1 pb-5 lg:grid-cols-2">
                <x-field name="business_name" :label="__('Shop name')" wire:model="business_name" autocomplete="off" />
                <x-select name="time_zone" :label="__('Time zone')" wire:model="time_zone">
                    <option value="Asia/Jakarta">{{ __('WIB (Jakarta)') }}</option>
                    <option value="Asia/Makassar">{{ __('WITA (Makassar)') }}</option>
                    <option value="Asia/Jayapura">{{ __('WIT (Jayapura)') }}</option>
                </x-select>
                <x-field name="address" :label="__('Address (optional)')" :hint="__('Printed on the receipt.')" wire:model="address" autocomplete="off" />
                <x-field name="owner_whatsapp" type="tel" :label="__('Owner WhatsApp number (optional)')" :hint="__('To receive the day closing summary.')" wire:model="owner_whatsapp" autocomplete="off" />
            </div>
        </section>

        <section class="tk-card overflow-hidden" aria-labelledby="sales-title">
            <div class="tk-card__head"><h2 id="sales-title" class="tk-card__title">{{ __('Sales') }}</h2></div>
            {{-- The whole row is the switch; the rate has its own row, as an input cannot sit inside a button. --}}
            <button type="button" role="switch" class="tk-row min-h-11 w-full text-left focus-visible:-outline-offset-3"
                aria-checked="{{ $tax_enabled ? 'true' : 'false' }}" x-bind:aria-checked="$wire.tax_enabled ? 'true' : 'false'"
                x-on:click="$wire.tax_enabled = ! $wire.tax_enabled">
                <span class="tk-row__text">
                    <span class="tk-row__title">{{ __('Add tax to sales') }}</span>
                    <span class="tk-row__sub">{{ __('Tax is added on top of the total and printed on the receipt.') }}</span>
                </span>
                <span class="tk-switch" aria-hidden="true"></span>
            </button>
            @include('livewire.partials.setting-number', ['name' => 'tax_rate', 'title' => __('Tax rate'), 'unit' => '%'])
            @include('livewire.partials.setting-number', ['name' => 'max_manual_discount', 'title' => __('Maximum manual discount for Kasir'), 'unit' => '%',
                'sub' => $limitSince
                    ? __('In force since :time. It does not apply to promos or to the Owner.', ['time' => $limitSince])
                    : __('It does not apply to promos or to the Owner.')])
            @include('livewire.partials.setting-number', ['name' => 'min_margin', 'title' => __('Minimum margin'), 'unit' => '%',
                'sub' => __('A price below this gets a warning on the product form, tier prices and goods received.')])
            @include('livewire.partials.setting-number', ['name' => 'default_opening_float', 'title' => __('Opening cash float'), 'prefix' => 'Rp',
                'inputmode' => 'numeric', 'width' => 'w-28 lg:w-36', 'sub' => __('Change in the drawer when the shop opens. Used at day closing.')])
        </section>

        <section class="tk-card overflow-hidden" aria-labelledby="restock-title">
            <div class="tk-card__head"><h2 id="restock-title" class="tk-card__title">{{ __('Restock advice') }}</h2></div>
            <div class="tk-row flex-wrap">
                <div class="tk-row__text basis-60">
                    <span id="service-level-title" class="tk-row__title">{{ __('Service level') }}</span>
                    <span class="tk-row__sub">{{ __('90%: less stock on the shelf, not much money tied up. 95%: runs out less often, but more money sits in stock.') }}</span>
                    @error('service_level')
                        <p class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                    @enderror
                </div>
                <div class="tk-seg" role="group" aria-labelledby="service-level-title">
                    @foreach ([90, 95] as $level)
                        <button type="button" aria-pressed="{{ (int) $service_level === $level ? 'true' : 'false' }}"
                            x-bind:aria-pressed="$wire.service_level == {{ $level }} ? 'true' : 'false'"
                            x-on:click="$wire.service_level = {{ $level }}">{{ $level.'%' }}</button>
                    @endforeach
                </div>
            </div>
            @include('livewire.partials.setting-number', ['name' => 'review_period_days', 'title' => __('Time between supplier orders'), 'unit' => __('days'),
                'inputmode' => 'numeric', 'sub' => __('Restock advice keeps enough stock for this many days.')])
        </section>
    </div>

    {{-- On phones the button stays in view above the bottom menu; -bottom-4 cancels the page's own padding. --}}
    <div class="sticky -bottom-4 z-10 -mx-4 border-t border-line bg-surface px-4 pt-3 pb-6 lg:hidden">
        @if (session('saved'))
            <p role="status" class="mb-2 flex items-center gap-1.5 text-body-sm font-semibold text-success">
                <x-icon.circle-check class="ic-xs" />{{ session('saved') }}
            </p>
        @endif
        <x-phone-form-errors />
        <button type="submit" class="tk-btn tk-btn--primary tk-btn--block">{{ __('Save changes') }}</button>
    </div>
</form>
