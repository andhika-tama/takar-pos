{{-- Like x-field, for a <select>. The slot holds the <option>s; extra attributes go to the <select>. --}}
@props(['name', 'label'])

<div class="flex flex-col gap-1">
    <label for="{{ $name }}" class="text-label">{{ $label }}</label>
    <select id="{{ $name }}" name="{{ $name }}"
        @error($name) aria-invalid="true" aria-describedby="{{ $name }}-error" @enderror
        {{ $attributes->class([
            'h-12 w-full rounded-md bg-surface px-3 text-body',
            $errors->has($name) ? 'border-2 border-danger' : 'border border-line-strong',
        ]) }}>
        {{ $slot }}
    </select>
    @error($name)
        <p id="{{ $name }}-error" class="flex items-start gap-1 text-body-sm text-danger">
            <x-icon.circle-x class="mt-0.5 size-4 shrink-0" />{{ $message }}
        </p>
    @enderror
</div>
