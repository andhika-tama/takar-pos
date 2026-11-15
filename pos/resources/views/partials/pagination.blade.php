{{-- Livewire pagination in Takar classes (DESIGN.md: Sebelumnya / Berikutnya as 48 px secondary buttons, the page count as text). --}}
@if ($paginator->hasPages())
    <nav aria-label="{{ __('Pages') }}" class="flex items-center justify-between gap-2">
        <button type="button" wire:click="previousPage('{{ $paginator->getPageName() }}')" {{ $paginator->onFirstPage() ? 'disabled' : '' }}
            class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted disabled:border-line disabled:bg-surface-muted disabled:text-fg-muted">
            {{ __('Previous') }}
        </button>
        <p class="text-body-sm text-fg-muted tabular-nums">{{ __('Page :page of :last', ['page' => $paginator->currentPage(), 'last' => $paginator->lastPage()]) }}</p>
        <button type="button" wire:click="nextPage('{{ $paginator->getPageName() }}')" {{ $paginator->hasMorePages() ? '' : 'disabled' }}
            class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted disabled:border-line disabled:bg-surface-muted disabled:text-fg-muted">
            {{ __('Next') }}
        </button>
    </nav>
@endif
