{{-- CAT-6: search by name, category or barcode, and take scans (resources/js/productPicker.js calls $wire.scanned).
     The component uses App\Livewire\Concerns\PicksProducts. "capped" adds the hint that only the first matches are listed. --}}
@props(['capped' => false])

<div x-data="productPicker" class="tk-field">
    <label for="product-search">{{ __('Search or scan products') }}</label>
    <div class="tk-search flex-none">
        <x-icon.search class="ic-sm pointer-events-none" />
        <input id="product-search" type="search" wire:model.live.debounce.300ms="search" data-scan="search" autocomplete="off" maxlength="64" x-on:keydown.enter.prevent
            @error('search') aria-invalid="true" aria-describedby="product-search-error" class="border-2 border-danger" @enderror>
    </div>
    <p class="tk-field__hint">
        {{ __('Name, category or barcode.') }}@if ($capped) {{ __('Only the first matches are listed; type more to narrow.') }}@endif
    </p>
    @error('search')
        <p id="product-search-error" role="alert" class="tk-field__error">
            <x-icon.circle-x class="ic-xs" />{{ $message }}
        </p>
    @enderror
</div>
