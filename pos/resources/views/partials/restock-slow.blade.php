{{-- MRG-2, D17: stock that does not sell, biggest capital first. Rows below 1024 px, a table from there. --}}
@if ($slow->isEmpty())
    <p class="text-body text-fg-muted">{{ __('No slow movers right now.') }}</p>
@else
    <div class="grid gap-4 lg:grid-cols-2">
        <x-stat :label="__('Capital tied up')" :value="rupiah($slow->sum('capital'))">{{ __(':count products, no sale in 30 days or more', ['count' => angka($slow->count())]) }}</x-stat>
        <x-stat :label="__('Idle the longest')" :value="$longest['lastDays'] === null ? __('Never sold') : __(':days days', ['days' => angka($longest['lastDays'])])">{{ $longest['name'] }}</x-stat>
    </div>

    <x-banner>{{ __('These products rarely sell but still hold capital. You can run a promo, stop ordering them for now, or deactivate them.') }}</x-banner>

    <section aria-labelledby="slow-title" class="tk-card overflow-hidden">
        <div class="tk-card__head">
            <h2 id="slow-title" class="tk-card__title">{{ __(':count slow movers', ['count' => angka($slow->count())]) }}</h2>
            <span class="text-caption text-fg-muted">{{ __('Biggest capital first') }}</span>
        </div>
        <table class="tk-table max-lg:block">
            <thead class="max-lg:hidden">
                <tr>
                    <th scope="col">{{ __('Product') }}</th>
                    <th scope="col" class="r">{{ __('Stock') }}</th>
                    <th scope="col">{{ __('Last sold') }}</th>
                    <th scope="col" class="r">{{ __('Sold in 8 weeks') }}</th>
                    <th scope="col" class="r">{{ __('Capital tied up') }}</th>
                    <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody class="max-lg:block">
                @foreach ($slow as $row)
                    <tr wire:key="slow-{{ $row['id'] }}" class="max-lg:flex max-lg:flex-wrap max-lg:items-center max-lg:gap-x-3 max-lg:gap-y-1 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-3 *:max-lg:border-0 *:max-lg:p-0">
                        <td class="font-semibold max-lg:min-w-0 max-lg:flex-1">{{ $row['name'] }}</td>
                        <td class="r max-lg:order-3 max-lg:text-body-sm max-lg:text-fg-muted"><span class="lg:hidden">{{ __('Stock') }}</span> {{ $row['stock'] }}</td>
                        <td class="text-fg-muted max-lg:order-3 max-lg:text-body-sm"><span class="lg:hidden">{{ __('Last sold') }}</span> {{ $row['lastDays'] === null ? __('Never') : __(':days days ago', ['days' => angka($row['lastDays'])]) }}</td>
                        <td class="r max-lg:order-3 max-lg:text-body-sm max-lg:text-fg-muted"><span class="lg:hidden">{{ __('Sold in 8 weeks') }}</span> {{ angka($row['sold']) }}</td>
                        <td class="r font-bold max-lg:order-2">{{ rupiah($row['capital']) }}</td>
                        <td class="r max-lg:order-4 max-lg:w-full">
                            <a href="{{ route('promos', ['product' => $row['id']]) }}" aria-label="{{ __('Create a promo for :name', ['name' => $row['name']]) }}"
                                class="tk-btn tk-btn--secondary h-11 max-lg:w-full"><x-icon.tag class="ic-sm" />{{ __('Create promo') }}</a>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endif
