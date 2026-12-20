{{-- CAT-6: search by name, category or barcode, and take scans (resources/js/productPicker.js calls $wire.scanned).
     The component uses App\Livewire\Concerns\PicksProducts. "capped" adds the hint that only the first matches are listed. --}}
@props(['capped' => false])

<div x-data="productPicker" class="flex flex-col gap-1">
    <label for="product-search" class="text-label">{{ __('Search or scan products') }}</label>
    <div class="relative">
        <x-icon.search class="pointer-events-none absolute top-3.5 left-3 size-5 text-fg-muted" />
        <input id="product-search" type="search" wire:model.live.debounce.300ms="search" data-scan="search" autocomplete="off" maxlength="64" x-on:keydown.enter.prevent
            @error('search') aria-invalid="true" aria-describedby="product-search-error" @enderror
            class="h-12 w-full rounded-md bg-surface pr-3 pl-10 text-body {{ $errors->has('search') ? 'border-2 border-danger' : 'border border-line-strong' }}">
    </div>
    <p class="text-body-sm text-fg-muted">
        {{ __('Name, category or barcode.') }}@if ($capped) {{ __('Only the first matches are listed; type more to narrow.') }}@endif
    </p>
    @error('search')
        <p id="product-search-error" role="alert" class="flex items-start gap-1 text-body-sm text-danger">
            <x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}
        </p>
    @enderror
</div>
