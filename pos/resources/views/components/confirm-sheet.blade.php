{{-- Confirm a destructive (or, with :danger="false", a final) action: a bottom sheet on phones, a centred dialog from 640 px. Escape and the scrim do not close it. The component's cancel() closes it. --}}
@props(['title', 'confirm', 'action', 'danger' => true])

<div class="fixed inset-0 z-30 bg-scrim"></div>
<div role="dialog" aria-modal="true" aria-labelledby="confirm-title" x-trap.noscroll="true"
    class="fixed inset-x-0 bottom-0 z-40 max-h-sheet overflow-y-auto rounded-t-lg bg-surface pb-safe shadow-sheet sm:inset-x-auto sm:top-1/2 sm:bottom-auto sm:left-1/2 sm:w-120 sm:-translate-x-1/2 sm:-translate-y-1/2 sm:rounded-lg">
    <div class="flex items-start justify-between gap-2 px-4 pt-4">
        <h2 id="confirm-title" class="pt-2 text-title">{{ $title }}</h2>
        <button type="button" wire:click="cancel" aria-label="{{ __('Close') }}" class="grid size-11 shrink-0 place-items-center rounded-md">
            <x-icon.x class="size-6" />
        </button>
    </div>
    <div class="px-4 pt-2 text-body">{{ $slot }}</div>
    <div class="flex gap-2 p-4">
        <button type="button" wire:click="cancel"
            class="h-12 flex-1 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">
            {{ __('Cancel') }}
        </button>
        <button type="button" wire:click="{{ $action }}" wire:loading.attr="disabled"
            class="h-12 flex-1 rounded-md px-4 text-label text-on-primary {{ $danger ? 'bg-danger' : 'bg-primary active:bg-primary-strong' }}">
            {{ $confirm }}
        </button>
    </div>
</div>
