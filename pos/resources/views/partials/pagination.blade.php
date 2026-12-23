{{-- Livewire pagination in Takar classes (REDESIGN.md section 5: Sebelumnya / Berikutnya as secondary buttons, the page count as text). --}}
@if ($paginator->hasPages())
    <nav aria-label="{{ __('Pages') }}" class="flex items-center justify-between gap-2">
        <button type="button" wire:click="previousPage('{{ $paginator->getPageName() }}')" {{ $paginator->onFirstPage() ? 'disabled' : '' }}
            class="tk-btn tk-btn--secondary">
            {{ __('Previous') }}
        </button>
        <p class="text-body-sm text-fg-muted tabular-nums">{{ __('Page :page of :last', ['page' => $paginator->currentPage(), 'last' => $paginator->lastPage()]) }}</p>
        <button type="button" wire:click="nextPage('{{ $paginator->getPageName() }}')" {{ $paginator->hasMorePages() ? '' : 'disabled' }}
            class="tk-btn tk-btn--secondary">
            {{ __('Next') }}
        </button>
    </nav>
@endif
