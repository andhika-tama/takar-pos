{{--
    The till's discount editor (SELL-2, KasirDiskon), for an item or the transaction; app.js decides which (editing). A popover,
    so a scan is refused while it is open (SCAN-3); Escape, Back and a tap outside close it and drop the draft.
    The browser gives the focus back to the opener, except after a tap outside: then to what was tapped, or else the opener.
--}}
<div id="till-discount" popover role="dialog" aria-modal="true" aria-labelledby="till-discount-title"
    x-data="{ opener: null, tapped: null }" @pointerdown.window="tapped = $event.target"
    x-effect="$el.togglePopover(editing !== null)" x-trap.noscroll.noreturn="editing !== null"
    @beforetoggle="if ($event.newState === 'open') { opener = document.activeElement; tapped = null }"
    @toggle="if ($event.newState === 'closed') { closeDiscount(); if (tapped && !$el.contains(tapped)) (tapped.closest('button, a, input, summary') ?? opener).focus() }"
    class="tk-sheet inset-x-0 top-auto bottom-0 m-0 h-auto max-h-sheet w-full max-w-full overflow-y-auto border-0 pb-[calc(20px+var(--safe-bottom))] text-fg backdrop:bg-scrim sm:inset-0 sm:m-auto sm:h-fit sm:w-120 sm:rounded-xl">
    <div class="tk-sheet__handle sm:hidden"></div>
    <div class="mb-3 flex items-center justify-between gap-2 short:mb-1.5">
        <h2 id="till-discount-title" class="tk-sheet__title">
            <span x-show="editing !== 'tx'">{{ __('Item discount') }}</span>
            <span x-show="editing === 'tx'">{{ __('Transaction discount') }}</span>
        </h2>
        <button type="button" @click="closeDiscount()" aria-label="{{ __('Close') }}" class="tk-iconbtn tk-iconbtn--plain">
            <x-icon.x class="ic" />
        </button>
    </div>
    {{-- The toast lies under this panel, which covers it on a short phone; it has been announced there. --}}
    <template x-if="editing !== null && toast?.kind === 'warning'">
        <p aria-hidden="true" class="tk-banner tk-banner--warning sticky top-0 z-10 mb-3 px-3 py-2"><x-icon.triangle-alert class="ic-sm" /><span x-text="toast?.text"></span></p>
    </template>
    <p class="-mt-1.5 mb-3.5 text-[15px] wrap-anywhere text-fg-muted" x-text="(discName ? discName + ' · ' : '') + rupiah(discBase)"></p>
    <div class="flex flex-col gap-3.5 short:gap-2.5">
        <div class="tk-seg" role="group" aria-label="{{ __('Discount type') }}">
            <button type="button" @click="discType = 'nominal'" :aria-pressed="discType === 'nominal'">{{ __('Rupiah') }}</button>
            <button type="button" @click="discType = 'percent'" :aria-pressed="discType === 'percent'">{{ __('Percent') }}</button>
        </div>
        <div class="tk-field">
            <label for="discount-amount">{{ __('Amount off') }}</label>
            <input id="discount-amount" type="text" x-model="discText" inputmode="decimal" autocomplete="off" @input="discError = ''" @keydown.enter="applyDiscount()"
                :aria-invalid="(discError !== '').toString()" aria-describedby="discount-error discount-limit" class="tk-input tk-input--money">
            <p id="discount-error" x-show="discError" x-effect="discError && $nextTick(() => $el.scrollIntoView({ block: 'nearest' }))" role="alert" class="tk-field__error"><x-icon.circle-x class="ic-xs" /><span x-text="discError"></span></p>
            {{-- PROMO-7: the limit binds the Kasir, never the Owner. --}}
            <span id="discount-limit" x-show="discountLimit" class="tk-field__hint" x-text="discountLimit"></span>
        </div>
        <p class="flex justify-between gap-2 text-[15px]">
            <span class="text-fg-muted" x-text="editing === 'tx' ? text.total_after : text.price_after"></span>
            <b data-discount-preview aria-live="polite" x-text="discountPreview === null ? '—' : rupiah(discountPreview)"></b>
        </p>
        <button type="button" @click="applyDiscount()" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block">{{ __('Apply discount') }}</button>
        <button type="button" @click="applyDiscount(true)" class="tk-btn tk-btn--ghost tk-btn--block text-danger">{{ __('Remove discount') }}</button>
    </div>
</div>
