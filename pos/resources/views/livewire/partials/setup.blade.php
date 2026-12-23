{{-- REDESIGN.md 7.3 BerandaKosong: the home page until the first sale. Only the first unfinished step has a button. --}}
@php
    $done = count(array_filter($setup, fn (array $step) => $step['done']));
    $next = array_key_first(array_filter($setup, fn (array $step) => ! $step['done']));
    // title, what the step asks for, what it says once done, the button's page and words
    $words = [
        'shop' => [__('Set up your shop'), __('Fill in the name, address and time zone of the shop.'), __('The shop name is filled in.'), 'settings', __('Set up your shop')],
        'category' => [__('Add category'), __('Group the products, for example Drinks and Snacks.'), __(':count categories', ['count' => angka($setup['category']['count'])]), 'categories', __('Add category')],
        'product' => [__('Add product'), __('Fill in the name, sell price and cost. The barcode can be scanned with a phone.'), __(':count products', ['count' => angka($setup['product']['count'])]), 'products', __('Add product')],
        'kasir' => [__('Add kasir'), __('Make an account for the person who minds the till.'), __(':count kasir', ['count' => angka($setup['kasir']['count'])]), 'staff', __('Add kasir')],
        'sale' => [__('Try selling one item'), __('Enter the stock through Goods received first, then finish one practice sale.'), null, 'pos', __('Start selling')],
    ];
@endphp

<x-page-head :title="__('Welcome to Takar, :name', ['name' => auth()->user()->name])" :sub="__('Five steps before the shop is ready to sell. :done of 5 done.', ['done' => $done])" />

<section class="tk-card max-w-215 overflow-hidden" aria-labelledby="setup-title">
    <div class="tk-card__head">
        <h2 id="setup-title" class="tk-card__title">{{ __('Set up the shop') }}</h2>
        <span class="text-body-sm font-semibold text-fg-muted">{{ $done }}/5</span>
    </div>
    <div class="px-5 pb-4" aria-hidden="true">
        <div class="flex h-2 overflow-hidden rounded-full bg-surface-muted">
            <div class="bg-primary" style="width: {{ $done * 20 }}%"></div>
        </div>
    </div>
    <ol>
        @foreach ($words as $key => [$title, $todo, $finished, $route, $button])
            @php($isDone = $setup[$key]['done'])
            <li class="flex flex-wrap items-center gap-4 border-t border-line px-5 py-4 {{ $key === $next ? 'bg-primary-subtle' : '' }}" wire:key="setup-{{ $key }}">
                <span class="grid size-8 flex-none place-items-center rounded-full font-extrabold {{ $isDone ? 'bg-success-subtle text-success' : ($key === $next ? 'bg-primary text-on-primary' : 'bg-surface-muted text-fg-muted') }}">
                    @if ($isDone)
                        <x-icon.check class="ic-sm" /><span class="sr-only">{{ __('Done') }}</span>
                    @else
                        {{ $loop->iteration }}
                    @endif
                </span>
                <span class="min-w-0 flex-1 basis-48">
                    <b class="block {{ $isDone ? 'text-fg-muted line-through' : '' }}">{{ $title }}</b>
                    <span class="block text-body-sm text-fg-muted">{{ $isDone ? $finished : $todo }}</span>
                </span>
                @if ($key === $next)
                    <a href="{{ route($route) }}" class="tk-btn tk-btn--primary">
                        @if (in_array($key, ['category', 'product', 'kasir'], true))
                            <x-icon.plus class="ic-sm" />
                        @endif
                        {{ $button }}
                    </a>
                @endif
            </li>
        @endforeach
    </ol>
</section>

@unless (config('takar.demo'))
    <x-banner class="max-w-215">
        {!! __('Want to try it first? Run Takar with :demo (TAKAR_DEMO=true) to see every screen filled for a year.', ['demo' => '<b>'.e(__('sample data')).'</b>']) !!}
    </x-banner>
@endunless

<div class="max-w-215">
    @include('livewire.partials.notices')
</div>
