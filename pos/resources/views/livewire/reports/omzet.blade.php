<div class="flex flex-col gap-6">
    <x-page-head :title="__('Reports')" />

    <div class="lg:w-60">
        <x-select name="year" :label="__('Year')" wire:model.live="year">
            @foreach ($years as $option)
                <option value="{{ $option }}" wire:key="year-{{ $option }}" @selected($option === $selected)>{{ $option }}</option>
            @endforeach
        </x-select>
    </div>

    @if ($overLimit)
        <div role="alert" class="flex items-start gap-2 rounded-md bg-warning-subtle p-3 text-body text-warning">
            <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />
            <p>{{ __('Cumulative omzet is above Rp4.800.000.000. Check with a tax adviser whether you still qualify for PPh Final 0,5%.') }}</p>
        </div>
    @endif

    <dl class="grid gap-3 lg:grid-cols-2">
        <div class="rounded-lg bg-surface p-4">
            <dt class="text-body-sm text-fg-muted">{{ __('Omzet :year', ['year' => $selected]) }}</dt>
            <dd class="text-money-lg tabular-nums">{{ rupiah($total) }}</dd>
            <dd class="text-body-sm text-fg-muted">{{ __('Net of voids and returns, without tax.') }}</dd>
        </div>
        <div class="rounded-lg bg-surface p-4">
            <dt class="flex items-center gap-2 text-body-sm text-fg-muted">
                {{ __('PPh Final estimate') }}
                <span class="inline-flex items-center gap-1 rounded-sm bg-surface-muted px-2 py-0.5 text-body-sm text-fg">
                    <x-icon.info class="size-4" />{{ __('Estimate') }}
                </span>
            </dt>
            <dd class="text-money-lg tabular-nums">{{ rupiah($pph) }}</dd>
            <dd class="text-body-sm text-fg-muted">{{ __('Not tax advice.') }}</dd>
        </div>
    </dl>

    <p class="text-body-sm text-fg-muted">{{ __('PPh Final 0,5% is estimated on the part of cumulative omzet above Rp500.000.000 in the calendar year, assuming an individual owner.') }}</p>

    {{-- Stacked rows on phones, a real table from 1024 px. --}}
    <table class="w-full bg-surface">
        <thead class="sr-only lg:not-sr-only">
            <tr class="bg-surface-muted text-left text-body-sm">
                <th scope="col" class="h-11 px-4">{{ __('Month') }}</th>
                <th scope="col" class="px-4 text-right">{{ __('Omzet') }}</th>
                <th scope="col" class="px-4 text-right">{{ __('Cumulative') }}</th>
                <th scope="col" class="px-4 text-right">{{ __('PPh Final estimate') }}</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-line">
            @foreach ($months as $month)
                <tr wire:key="month-{{ $month['month'] }}" class="grid grid-cols-2 gap-x-3 gap-y-1 p-4 lg:table-row lg:p-0">
                    <td class="text-label lg:h-11 lg:px-4">{{ $month['name'] }}</td>
                    <td class="text-right text-money-sm tabular-nums lg:px-4 lg:text-body">{{ rupiah($month['omzet']) }}</td>
                    <td class="col-span-2 text-body-sm text-fg-muted tabular-nums lg:hidden">
                        {{ __('Cumulative') }} {{ rupiah($month['cumulative']) }} · {{ __('PPh Final estimate') }} {{ rupiah($month['pph']) }}
                    </td>
                    <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ rupiah($month['cumulative']) }}</td>
                    <td class="hidden px-4 text-right tabular-nums lg:table-cell">{{ rupiah($month['pph']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
