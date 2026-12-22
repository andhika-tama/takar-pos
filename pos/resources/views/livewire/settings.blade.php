<form wire:submit="save" class="flex flex-col gap-8">
    <x-page-head :title="__('Settings')" />

    @if (session('saved'))
        <p role="status" class="flex items-start gap-2 rounded-md bg-success-subtle p-3 text-body text-success">
            <x-icon.circle-check class="mt-0.5 size-5 shrink-0" />{{ session('saved') }}
        </p>
    @endif

    <section class="flex flex-col gap-4">
        <h2 class="text-title">{{ __('Shop') }}</h2>
        <x-field name="business_name" :label="__('Shop name')" wire:model="business_name" autocomplete="off" />
        <x-field name="address" :label="__('Address (optional)')" wire:model="address" autocomplete="off" />
        <x-select name="time_zone" :label="__('Time zone')" wire:model="time_zone">
            <option value="Asia/Jakarta">{{ __('WIB (Jakarta)') }}</option>
            <option value="Asia/Makassar">{{ __('WITA (Makassar)') }}</option>
            <option value="Asia/Jayapura">{{ __('WIT (Jayapura)') }}</option>
        </x-select>
        <x-field name="owner_whatsapp" type="tel" :label="__('Owner WhatsApp number (optional)')" wire:model="owner_whatsapp" autocomplete="off" />
    </section>

    <section class="flex flex-col gap-4">
        <h2 class="text-title">{{ __('Sales') }}</h2>
        <label class="flex min-h-12 items-center gap-3 text-label">
            <input type="checkbox" wire:model="tax_enabled" class="size-5 accent-primary">
            {{ __('Add tax to sales') }}
        </label>
        <x-field name="tax_rate" :label="__('Tax rate (%)')" wire:model="tax_rate" inputmode="decimal" autocomplete="off" />
        <x-field name="default_opening_float" money :label="__('Default opening float')" wire:model="default_opening_float" inputmode="numeric" autocomplete="off" />
        <x-field name="min_margin" :label="__('Minimum margin (%)')" wire:model="min_margin" inputmode="decimal" autocomplete="off" />
        <div class="flex flex-col gap-1">
            <x-field name="max_manual_discount" :label="__('Maximum manual discount for Kasir (%)')" wire:model="max_manual_discount" inputmode="decimal" autocomplete="off" />
            @if ($limitSince)
                <p class="text-body-sm text-fg-muted">{{ __('In force since :time. It does not apply to promos or to the Owner.', ['time' => $limitSince]) }}</p>
            @endif
        </div>
    </section>

    <section class="flex flex-col gap-4">
        <h2 class="text-title">{{ __('Restock') }}</h2>
        <x-select name="service_level" :label="__('Service level')" wire:model="service_level">
            <option value="90">{{ __('90% (less stock on the shelf)') }}</option>
            <option value="95">{{ __('95% (runs out less often)') }}</option>
        </x-select>
        <x-field name="review_period_days" :label="__('Days between supplier orders')" wire:model="review_period_days" inputmode="numeric" autocomplete="off" />
    </section>

    {{-- On phones the button stays in view above the bottom navigation. --}}
    <div class="sticky bottom-0 z-10 -mx-4 border-t border-line bg-surface p-4 lg:static lg:mx-0 lg:border-0 lg:bg-transparent lg:p-0">
        <button type="submit" class="h-12 w-full rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong lg:w-auto">
            {{ __('Save') }}
        </button>
    </div>
</form>
