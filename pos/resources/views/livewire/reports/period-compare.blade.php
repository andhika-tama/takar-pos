{{-- This week and this month against the same days before. --}}
<section aria-label="{{ __('This week') }} · {{ __('This month') }}">
    <div class="grid gap-3 lg:grid-cols-2 lg:gap-4">
        @foreach ($compare as $kpi)
            <x-stat wire:key="kpi-{{ $loop->index }}" :label="$kpi['label']" :value="rupiah($kpi['amount'])">
                {{-- The comparison is never green or red (DESIGN.md KPI tile). --}}
                @if ($kpi['trend'] === 'up')
                    <x-icon.trending-up class="ic-xs" /><span class="sr-only">{{ __('Up') }}</span>
                @elseif ($kpi['trend'] === 'down')
                    <x-icon.trending-down class="ic-xs" /><span class="sr-only">{{ __('Down') }}</span>
                @endif
                {{ $kpi['comparison'] }}
            </x-stat>
        @endforeach
    </div>
</section>
