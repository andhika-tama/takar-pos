{{-- In a phone save bar: the field in error may be off screen. The keys left out are refused list actions with their own banner. --}}
@if (collect($errors->keys())->diff(['delete', 'promo', 'search'])->isNotEmpty())
    <p role="status" class="flex basis-full items-center gap-1.5 pb-2 text-body-sm font-semibold text-danger lg:hidden">
        <x-icon.circle-x class="ic-xs" />{{ __('Something still needs correcting.') }}
    </p>
@endif
