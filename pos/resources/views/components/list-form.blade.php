{{-- REDESIGN.md 5 and 7.5: a list and its form in two columns from 1024 px, where the form is always there. On phones
     the list comes first; `open` (the component's showForm) shows the form instead, with the save bar stuck at the
     bottom. The columns come from the caller's class. `editing` offers Batal on a wide screen too. --}}
@props(['open', 'title', 'save' => 'save', 'editing' => false, 'formFirst' => false, 'list', 'footer'])

<div {{ $attributes->class('grid grid-cols-1 gap-4 lg:items-start') }}>
    @unless ($formFirst)
        <div class="min-w-0 {{ $open ? 'max-lg:hidden' : '' }}">{{ $list }}</div>
    @endunless
    <form wire:submit="{{ $save }}" data-list-form aria-labelledby="list-form-title" class="tk-card min-w-0 {{ $open ? '' : 'max-lg:hidden' }}">
        <div class="tk-card__head"><h2 id="list-form-title" tabindex="-1" class="tk-card__title">{{ $title }}</h2></div>
        {{-- Opened on a phone, as on the product form: the page starts at the top with focus on the heading. --}}
        @if ($open)
            <span wire:key="list-form-opened" hidden x-data x-init="if (matchMedia('(max-width: 1023px)').matches) {
                $el.closest('main').scrollTo(0, 0);
                $nextTick(() => $el.closest('form').querySelector('h2').focus({ preventScroll: true }));
            }"></span>
        @endif
        <div class="flex flex-col gap-4 px-5 pt-1 pb-5">{{ $slot }}</div>
        {{-- -bottom-4 cancels the page's own padding, so the bar sits on the bottom menu. --}}
        <div {{ $footer->attributes->class('flex flex-wrap items-center justify-end gap-2.5 border-t border-line bg-surface px-5 py-3.5 max-lg:pb-6 max-lg:sticky max-lg:-bottom-4 max-lg:z-10 rounded-b-lg') }}>
            <x-phone-form-errors />
            @if ($open)
                <button type="button" wire:click="cancel" class="tk-btn tk-btn--secondary {{ $editing ? '' : 'lg:hidden' }}">{{ __('Cancel') }}</button>
            @endif
            {{ $footer }}
        </div>
    </form>
    @if ($formFirst)
        <div class="min-w-0 {{ $open ? 'max-lg:hidden' : '' }}">{{ $list }}</div>
    @endif
</div>
