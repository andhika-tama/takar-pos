{{-- "Perlu perhatian", on the home page of a new shop too (OPS-3). --}}
@php
    // Written out, so periksa.mjs can check each class exists.
    $tones = ['danger' => 'tk-attn__icon--danger', 'warning' => 'tk-attn__icon--warning', 'primary' => 'tk-attn__icon--primary', 'neutral' => 'tk-attn__icon--neutral'];
@endphp
<section id="notices" class="tk-card order-1 overflow-hidden" aria-labelledby="notices-title">
    <div class="tk-card__head max-lg:px-4 max-lg:pt-3.5">
        <h2 id="notices-title" class="tk-card__title">{{ __('Needs attention') }}</h2>
        @if ($notices)
            <span class="tk-count">{{ count($notices) }}</span>
        @endif
    </div>
    @forelse ($notices as $notice)
        <a href="{{ $notice['href'] }}" class="tk-attn focus-visible:-outline-offset-3 max-lg:px-4 max-lg:py-3" wire:key="notice-{{ $loop->index }}">
            <span class="tk-attn__icon {{ $tones[$notice['tone']] }}"><x-dynamic-component :component="'icon.'.$notice['icon']" class="ic-sm" /></span>
            <span class="tk-attn__text">
                <span class="tk-attn__title block">{{ $notice['text'] }}</span>
                @if ($notice['sub'])
                    <span class="tk-attn__sub">{{ $notice['sub'] }}</span>
                @endif
            </span>
            <x-icon.chevron-right class="ic-sm text-fg-muted" />
        </a>
    @empty
        <p class="flex items-center gap-2 border-t border-line px-5 py-3.5"><x-icon.circle-check class="ic-sm text-success" />{{ __('All is well') }}</p>
    @endforelse
    {{-- OPS-3: the last good backup, always. --}}
    <p class="border-t border-line px-4 py-3 text-body-sm text-fg-muted lg:px-5">{{ $lastBackup ? __('Last backup: :time', ['time' => $lastBackup]) : __('No backup yet.') }}</p>
</section>
