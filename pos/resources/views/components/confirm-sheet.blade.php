{{-- Confirm a destructive (or, with :danger="false", a final) action: a bottom sheet on phones, a centred dialog from 640 px. The component's cancel() closes it, also on Escape; the scrim does not. --}}
@props(['title', 'confirm', 'action', 'danger' => true])

<div class="tk-overlay z-40 sm:items-center sm:justify-center sm:p-6">
    <div role="dialog" aria-modal="true" aria-labelledby="confirm-title" x-trap.noscroll="true" x-on:keydown.escape="$wire.cancel()"
        class="tk-sheet tk-dialog max-h-sheet max-w-none overflow-y-auto rounded-b-none px-4 pt-2.5 pb-[calc(1rem+var(--safe-bottom))] sm:max-w-110 sm:rounded-b-xl sm:p-6">
        <div class="tk-sheet__handle mb-0 shrink-0 sm:hidden"></div>
        <div class="flex items-start justify-between gap-2">
            <h2 id="confirm-title" class="tk-sheet__title pt-2">{{ $title }}</h2>
            <button type="button" wire:click="cancel" aria-label="{{ __('Close') }}" class="tk-iconbtn tk-iconbtn--plain">
                <x-icon.x class="ic" />
            </button>
        </div>
        <div class="text-body">{{ $slot }}</div>
        {{-- Long labels wrap instead of overflowing at 360 px. --}}
        <div class="grid grid-cols-2 gap-2">
            <button type="button" wire:click="cancel" class="tk-btn tk-btn--secondary h-auto min-h-12 px-3 py-2 whitespace-normal">
                {{ __('Back') }}
            </button>
            <button type="button" wire:click="{{ $action }}" wire:loading.attr="disabled"
                class="tk-btn h-auto min-h-12 px-3 py-2 whitespace-normal {{ $danger ? 'tk-btn--danger' : 'tk-btn--primary' }}">
                {{ $confirm }}
            </button>
        </div>
    </div>
</div>
