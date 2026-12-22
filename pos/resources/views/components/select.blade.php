{{-- Like x-field, for a <select>. The slot holds the <option>s; extra attributes go to the <select>. --}}
@props(['name', 'label'])

<div class="tk-field {{ $errors->has($name) ? 'tk-field--error' : '' }}">
    <label for="{{ $name }}">{{ $label }}</label>
    <select id="{{ $name }}" name="{{ $name }}"
        @error($name) aria-invalid="true" aria-describedby="{{ $name }}-error" @enderror
        {{ $attributes->class('tk-input tk-select') }}>
        {{ $slot }}
    </select>
    @error($name)
        <p id="{{ $name }}-error" class="tk-field__error">
            <x-icon.circle-x class="ic-xs" />{{ $message }}
        </p>
    @enderror
</div>
