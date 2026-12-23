{{-- Label above, field, then the hint and the error with circle-x. Extra attributes go to the <input>; the slot sits inside the field on the right. A money field shows Rp inside on the left and right-aligns the digits. --}}
@props(['name', 'label', 'money' => false, 'hint' => null])

<div class="tk-field {{ $errors->has($name) ? 'tk-field--error' : '' }}">
    <label for="{{ $name }}">{{ $label }}</label>
    <div class="relative">
        @if ($money)
            <span aria-hidden="true" class="pointer-events-none absolute inset-y-0 left-3.5 flex items-center text-body text-fg-muted">{{ 'Rp' }}</span>
        @endif
        @php($describedBy = trim(($hint ? $name.'-hint ' : '').($errors->has($name) ? $name.'-error' : '')))
        <input id="{{ $name }}" name="{{ $name }}"
            @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
            @error($name) aria-invalid="true" @enderror
            {{ $attributes->class(['tk-input placeholder:text-fg-muted', 'tk-input--money pl-11' => $money, 'pr-12' => $slot->isNotEmpty()]) }}>
        {{ $slot }}
    </div>
    @if ($hint)
        <span id="{{ $name }}-hint" class="tk-field__hint">{{ $hint }}</span>
    @endif
    @error($name)
        <p id="{{ $name }}-error" class="tk-field__error">
            <x-icon.circle-x class="ic-xs" />{{ $message }}
        </p>
    @enderror
</div>
