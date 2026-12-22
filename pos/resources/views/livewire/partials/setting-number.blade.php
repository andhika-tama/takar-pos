{{-- One .tk-row of settings (REDESIGN.md 7.8): the words are the input's label; the input and its unit sit on the right. --}}
@php($describedBy = trim((empty($sub) ? '' : $name.'-sub ').($errors->has($name) ? $name.'-error' : '')))
<div class="tk-row {{ $errors->has($name) ? 'tk-field--error' : '' }}">
    <div class="tk-row__text">
        <label for="{{ $name }}" class="tk-row__title">{{ $title }}</label>
        @if (! empty($sub))
            <span id="{{ $name }}-sub" class="tk-row__sub">{{ $sub }}</span>
        @endif
        @error($name)
            <p id="{{ $name }}-error" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
        @enderror
    </div>
    <div class="flex flex-none items-center gap-2">
        @isset($prefix)
            <span aria-hidden="true" class="text-fg-muted">{{ $prefix }}</span>
        @endisset
        <input id="{{ $name }}" name="{{ $name }}" wire:model="{{ $name }}" inputmode="{{ $inputmode ?? 'decimal' }}" autocomplete="off"
            @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @error($name) aria-invalid="true" @enderror
            class="tk-input {{ $width ?? 'w-20 lg:w-24' }} text-right font-semibold">
        @isset($unit)
            <span class="w-7 text-fg-muted">{{ $unit }}</span>
        @endisset
    </div>
</div>
