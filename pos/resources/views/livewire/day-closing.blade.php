<div class="flex flex-col gap-6">
    @cannot('owner')
        {{-- The Kasir gets the plain layout (no Owner menu), so the page carries its own title and way back. --}}
        <div class="flex flex-col gap-2">
            <a href="{{ route('pos') }}" class="inline-flex h-11 items-center gap-1 self-start text-label text-primary underline">
                <x-icon.arrow-left class="size-5" />{{ __('Back to selling') }}
            </a>
            <h1 class="text-title">{{ __('Day closing') }}</h1>
        </div>
    @endcannot

    @can('owner')
        <x-field name="business_date" type="date" :label="__('Business date')" wire:model.live="business_date" max="{{ $today }}" />
    @endcan
    @error('business_date')
        <p role="alert" class="flex items-start gap-2 rounded-md bg-danger-subtle p-3 text-body text-danger">
            <x-icon.circle-x class="mt-0.5 size-5 shrink-0" />{{ $message }}
        </p>
    @enderror

    @if (! $closing)
        {{-- Step 1, Hitung. Blind: nothing here may show or hint at the expected cash or the day's totals (CLOSE-2). --}}
        {{-- Ruling M4-10: refused while this device has unsent sales (resources/js/app.js). --}}
        <form wire:submit="confirm" data-unsent-guard="{{ __('Day closing has to wait: :count sales not sent yet. Connect to the internet and wait until they are sent.') }}" class="flex flex-col gap-4">
            <p class="text-body text-fg-muted">{{ __('Count the cash in the drawer and enter the amount. The expected cash is shown only after the count is locked.') }}</p>
            <x-field name="opening_float" money :label="__('Opening float')" wire:model="opening_float" inputmode="numeric" autocomplete="off" />
            <x-field name="counted_cash" money :label="__('Counted cash')" wire:model="counted_cash" inputmode="numeric" autocomplete="off" />
            <x-field name="qris_merchant_total" money :label="__('QRIS total in the merchant app (optional)')" wire:model="qris_merchant_total" inputmode="numeric" autocomplete="off" />
            <x-field name="note" :label="__('Note (optional)')" wire:model="note" autocomplete="off" />

            <div class="sticky bottom-0 z-10 -mx-4 border-t border-line bg-surface p-4 lg:static lg:mx-0 lg:border-0 lg:bg-transparent lg:p-0">
                <x-unsent-refusal class="mb-2 lg:max-w-100" />
                <button type="submit" class="flex h-14 w-full items-center justify-center gap-2 rounded-md bg-primary text-label-lg text-on-primary active:bg-primary-strong lg:max-w-100">
                    <x-icon.wallet class="size-5" />{{ __('Lock the count') }}
                </button>
            </div>
        </form>

        @if ($confirming)
            <x-confirm-sheet :title="__('Lock the count?')" :confirm="__('Lock the count')" action="close" :danger="false">
                <p class="text-money-md tabular-nums">{{ __('Counted cash') }}: {{ rupiah((int) $counted_cash) }}</p>
                <p class="mt-2">{{ __('The count cannot be changed after it is locked.') }}</p>
            </x-confirm-sheet>
        @endif
    @else
        {{-- Step 2, Hasil. --}}
        <p role="status" class="flex items-start gap-2 rounded-md bg-success-subtle p-3 text-body text-success">
            <x-icon.circle-check class="mt-0.5 size-5 shrink-0" />
            {{ __('Closed by :name, :time.', ['name' => $closing->countedBy->name, 'time' => waktu($closing->closed_at, $timeZone)]) }}
        </p>

        <section class="flex flex-col gap-3 rounded-lg bg-surface p-4">
            <h2 class="text-title">{{ __('Cash') }}</h2>
            <dl class="flex flex-col gap-2 tabular-nums">
                <div class="flex items-baseline justify-between gap-3"><dt class="text-body">{{ __('Expected cash') }}</dt><dd class="text-money-md">{{ rupiah($closing->expected_cash) }}</dd></div>
                <div class="flex items-baseline justify-between gap-3"><dt class="text-body">{{ __('Counted cash') }}</dt><dd class="text-money-md">{{ rupiah($closing->counted_cash) }}</dd></div>
                <div class="flex items-center justify-between gap-3"><dt class="text-label">{{ __('Difference') }}</dt><dd><x-selisih :amount="$closing->cash_variance" /></dd></div>
            </dl>
            <dl class="flex flex-col gap-1 border-t border-line pt-3 text-body-sm text-fg-muted tabular-nums">
                <div class="flex justify-between gap-3"><dt>{{ __('Opening float') }}</dt><dd>{{ rupiah($closing->opening_float) }}</dd></div>
                <div class="flex justify-between gap-3"><dt>{{ __('Cash sales') }}</dt><dd>{{ rupiah($totals['tunai']) }}</dd></div>
                <div class="flex justify-between gap-3"><dt>{{ __('Refunds') }}</dt><dd>−{{ rupiah($totals['refunds']) }}</dd></div>
            </dl>
            @if ($closing->note)
                <p class="text-body">{{ __('Note') }}: {{ $closing->note }}</p>
            @endif
        </section>

        @if ($late['count'] > 0)
            {{-- OFF-4: offline Tunai that reached the server after the lock. The locked count above stays as counted. --}}
            <section class="flex flex-col gap-3 rounded-lg bg-warning-subtle p-4">
                <h2 class="flex items-center gap-2 text-title text-warning"><x-icon.clock class="size-5" />{{ __('Received after closing') }}</h2>
                <dl class="flex flex-col gap-2 tabular-nums">
                    <div class="flex justify-between gap-3"><dt class="text-body">{{ __('Cash sales') }} ({{ angka($late['count']) }})</dt><dd class="text-money-sm">{{ rupiah($late['total']) }}</dd></div>
                    <div class="flex items-center justify-between gap-3"><dt class="text-label">{{ __('Difference including these') }}</dt><dd><x-selisih :amount="$closing->cash_variance - $late['total']" /></dd></div>
                </dl>
            </section>
        @endif

        <section class="flex flex-col gap-3 rounded-lg bg-surface p-4">
            <h2 class="text-title">{{ __('Sales') }}</h2>
            <dl class="flex flex-col gap-2 tabular-nums">
                <div class="flex justify-between gap-3"><dt class="text-body">{{ __('Transactions') }}</dt><dd class="text-money-sm">{{ angka($totals['sales']) }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-body">{{ __('Omzet') }}</dt><dd class="text-money-sm">{{ rupiah($totals['omzet']) }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-body">{{ __('QRIS (POS)') }}</dt><dd class="text-money-sm">{{ rupiah($closing->qris_pos_total) }}</dd></div>
                <div class="flex justify-between gap-3">
                    <dt class="text-body">{{ __('QRIS (merchant app)') }}</dt>
                    <dd class="text-money-sm">{{ $closing->qris_merchant_total === null ? '' : rupiah($closing->qris_merchant_total) }}</dd>
                </div>
                <div class="flex items-center justify-between gap-3"><dt class="text-label">{{ __('QRIS difference') }}</dt><dd><x-selisih :amount="$closing->qris_difference" /></dd></div>
            </dl>
            @if ($closing->qris_recorded_at)
                <p class="text-body-sm text-fg-muted">{{ __('QRIS total recorded by :name, :time.', ['name' => $closing->qrisRecordedBy->name, 'time' => waktu($closing->qris_recorded_at, $timeZone)]) }}</p>
            @endif

            @can('owner')
                <form wire:submit="saveMerchantQris" class="flex flex-col gap-2 border-t border-line pt-3">
                    <x-field name="qris_merchant_total" money :label="__('QRIS total in the merchant app')" wire:model="qris_merchant_total" inputmode="numeric" autocomplete="off" />
                    <button type="submit" class="h-12 self-start rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted">{{ __('Save') }}</button>
                </form>
            @endcan
        </section>

        @if ($gaps > 0 || $rejected > 0)
            {{-- Ruling M4-14: offline sales still needing the Owner. Only the Owner has the pages, so a Kasir sees the counts alone. --}}
            <section class="flex flex-col gap-2 rounded-lg bg-warning-subtle p-4 text-warning">
                <h2 class="flex items-center gap-2 text-title"><x-icon.triangle-alert class="size-5" />{{ __('Needs the Owner') }}</h2>
                @if ($gaps > 0)
                    <p class="text-body">{{ \App\Support\ReviewNotices::gapsText($gaps) }}@can('owner') · <a href="{{ route('stock.gaps') }}" class="text-label underline underline-offset-4">{{ __('Review') }}</a>@endcan</p>
                @endif
                @if ($rejected > 0)
                    <p class="text-body">{{ \App\Support\ReviewNotices::rejectedText($rejected) }}@can('owner') · <a href="{{ route('sales.rejected') }}" class="text-label underline underline-offset-4">{{ __('Review') }}</a>@endcan</p>
                @endif
            </section>
        @endif

        @if ($ownerWhatsapp)
            <button type="button" data-wa-number="{{ $ownerWhatsapp }}"
                data-wa-closing="{{ json_encode([
                    'business_date' => $closing->business_date->toDateString(),
                    'omzet' => $totals['omzet'],
                    'tunai' => $totals['tunai'],
                    'qris_pos_total' => $closing->qris_pos_total,
                    'cash_variance' => $closing->cash_variance,
                    'qris_difference' => $closing->qris_difference,
                    'stock_gaps' => $gaps,
                    'rejected_syncs' => $rejected,
                ]) }}"
                class="flex h-12 w-full items-center justify-center gap-2 rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong lg:w-auto lg:self-start">
                <x-icon.send class="size-5" />{{ __('Send summary on WA') }}
            </button>
        @else
            <p class="flex items-start gap-2 rounded-md bg-surface-muted p-3 text-body text-fg">
                <x-icon.info class="mt-0.5 size-5 shrink-0" />{{ __('Add the Owner WhatsApp number in Settings to send the summary.') }}
            </p>
        @endif

        @can('owner')
            <button type="button" wire:click="confirmReopen" class="h-12 self-start rounded-md border border-danger bg-surface px-4 text-label text-danger active:bg-danger-subtle">
                {{ __('Reopen closing') }}
            </button>
        @endcan

        @if ($reopening)
            <x-confirm-sheet :title="__('Reopen this closing?')" :confirm="__('Reopen closing')" action="reopen">
                <p class="mb-4">{{ __('The count stays on record. A new count is needed after reopening.') }}</p>
                <x-field name="reopen_reason" :label="__('Reason')" wire:model="reopen_reason" autocomplete="off" />
            </x-confirm-sheet>
        @endif
    @endif
</div>
