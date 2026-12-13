{{-- The till's discount editor (SELL-2), for an item or the transaction; app.js decides which (editing). One root element: it sits in <template x-if>. --}}
<div class="mt-2 flex flex-col gap-2">
    <div class="grid grid-cols-2" role="group" aria-label="{{ __('Discount type') }}">
        <button type="button" @click="discType = 'percent'" :aria-pressed="discType === 'percent'" :class="discType === 'percent' ? 'bg-primary text-on-primary' : 'bg-surface text-fg'"
            class="h-12 rounded-l-md border border-line-strong text-label">{{ __('Percent') }}</button>
        <button type="button" @click="discType = 'nominal'" :aria-pressed="discType === 'nominal'" :class="discType === 'nominal' ? 'bg-primary text-on-primary' : 'bg-surface text-fg'"
            class="h-12 rounded-r-md border border-l-0 border-line-strong text-label">{{ __('Rupiah') }}</button>
    </div>
    <label class="flex flex-col gap-1">
        <span class="text-label">{{ __('Discount') }}</span>
        <input type="text" x-model="discText" inputmode="decimal" autocomplete="off" @keydown.enter="applyDiscount()" :aria-invalid="(discError !== '').toString()"
            :class="discError ? 'border-2 border-danger' : 'border border-line-strong'"
            class="h-12 rounded-md bg-surface px-3 text-right text-body tabular-nums">
    </label>
    <p x-show="discError" class="flex items-center gap-1 text-body-sm text-danger"><x-icon.circle-x class="size-4 shrink-0" /><span x-text="discError"></span></p>
    <div class="flex gap-2">
        <button type="button" @click="applyDiscount()" class="h-12 flex-1 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">{{ __('Apply') }}</button>
        <button type="button" @click="applyDiscount(true)" class="h-12 px-3 text-label text-primary underline-offset-4 hover:underline">{{ __('Remove discount') }}</button>
    </div>
</div>
