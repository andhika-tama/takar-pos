@php
    $owner = auth()->user()->can('owner');
    $at = $closing ? 1 : 0; // the step on screen; the third, Kirim, happens in WhatsApp
@endphp
{{-- Without the Owner's bottom menu the page fills the screen, so the button bar sits at its bottom edge. --}}
<div class="flex flex-col gap-4 lg:gap-6 {{ $owner ? '' : 'min-h-[calc(100dvh-1rem)]' }}">
    <x-page-head :title="__('Day closing')" :back="$owner ? route('closing') : null" />

    <div class="tk-steps">
        @foreach ([__('Count'), __('Check'), __('Send')] as $step => $label)
            @if ($step)
                <span aria-hidden="true" class="text-line-strong">—</span>
            @endif
            <span class="flex items-center gap-1.5 {{ $step === $at ? 'on' : ($step < $at ? 'done' : '') }}" @if ($step === $at) aria-current="step" @endif><b>{{ $step + 1 }}</b>{{ $label }}</span>
        @endforeach
    </div>

    @error('business_date')
        <x-banner :tone="'danger'">{{ $message }}</x-banner>
    @enderror

    @if (! $closing || $owner)
        <div>
            <p class="text-body-sm font-semibold text-fg-muted">{{ __('Business day') }}</p>
            <p class="text-label-lg font-bold">{{ $date->translatedFormat('l, j F Y') }}</p>
        </div>
    @endif

    @if (! $closing)
        {{-- Step 1, Hitung. Blind: nothing here may show or hint at the expected cash or the day's totals (CLOSE-2). --}}
        {{-- Ruling M4-10: refused while this device has unsent sales (resources/js/app.js). --}}
        <form wire:submit="confirm" data-unsent-guard="{{ __('Day closing has to wait: :count sales not sent yet. Connect to the internet and wait until they are sent.') }}" class="flex flex-1 flex-col gap-4.5 lg:max-w-140">
            <x-banner>{{ __('Count the cash in the drawer, including the opening float. The expected amount appears only after the count is locked, so the count stays honest.') }}</x-banner>
            <x-field name="opening_float" money :label="__('Opening float')" wire:model="opening_float" inputmode="numeric" autocomplete="off" />
            <x-field name="counted_cash" money :label="__('Counted cash')" wire:model="counted_cash" inputmode="numeric" autocomplete="off" />
            <x-field name="qris_merchant_total" money :label="__('QRIS total in the merchant app (optional)')" :hint="__('Used to check the QRIS recorded at the till.')" wire:model="qris_merchant_total" inputmode="numeric" autocomplete="off" />
            <div class="tk-field {{ $errors->has('note') ? 'tk-field--error' : '' }}">
                <label for="note">{{ __('Note (optional)') }}</label>
                <textarea id="note" name="note" wire:model="note" maxlength="500" placeholder="{{ __('e.g. a torn note in the drawer') }}"
                    @error('note') aria-invalid="true" aria-describedby="note-error" @enderror class="tk-input h-22 resize-none placeholder:text-fg-muted px-3.5 py-3"></textarea>
                @error('note')
                    <p id="note-error" class="tk-field__error"><x-icon.circle-x class="ic-xs" />{{ $message }}</p>
                @enderror
            </div>

            <div class="sticky -bottom-4 z-10 -mx-4 mt-auto -mb-4 bg-surface px-4 pt-3 shadow-sheet {{ $owner ? 'pb-3.5 lg:static lg:m-0 lg:bg-transparent lg:p-0 lg:shadow-none' : 'pb-[calc(14px+var(--safe-bottom))]' }}">
                <x-unsent-refusal class="mb-2" />
                <button type="submit" class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block"><x-icon.lock class="ic-sm" />{{ __('Lock the count') }}</button>
                <p class="mt-2 text-center text-[13px] text-fg-muted">{{ __('The count cannot be changed after it is locked.') }}</p>
            </div>
        </form>

        @if ($confirming)
            <x-confirm-sheet :title="__('Lock the count?')" :confirm="__('Lock the count')" action="close" :danger="false">
                <p class="text-money-md tabular-nums">{{ __('Counted cash') }}: {{ rupiah((int) $counted_cash) }}</p>
                <p class="mt-2">{{ __('The count cannot be changed after it is locked.') }}</p>
            </x-confirm-sheet>
        @endif
    @else
        {{-- Step 2, Cek. --}}
        @php
            [$tone, $icon, $verdict] = match ($closing->cash_variance <=> 0) {
                0 => ['bg-success-subtle text-success', 'circle-check', __('Balanced')],
                -1 => ['bg-danger-subtle text-danger', 'circle-x', __('Cash short')],
                1 => ['bg-warning-subtle text-warning', 'triangle-alert', __('Cash over')],
            };
            $rows = 'grid grid-cols-[1fr_auto] gap-x-4 gap-y-2 text-[15px] [&_dd]:text-right';
        @endphp
        <div class="flex flex-1 flex-col gap-4 lg:max-w-140">
            <div role="status" class="rounded-lg px-4.5 py-4 {{ $tone }}">
                <p class="flex items-center gap-2 font-bold"><x-dynamic-component :component="'icon.'.$icon" class="ic-sm" />{{ $verdict }}</p>
                <p class="mt-0.5 text-money-xl">{{ rupiah(abs($closing->cash_variance)) }}</p>
                <p class="text-body-sm">{{ __('Counted :counted · expected :expected', ['counted' => rupiah($closing->counted_cash), 'expected' => rupiah($closing->expected_cash)]) }}</p>
            </div>

            @if ($late['count'] > 0)
                {{-- OFF-4: offline Tunai that reached the server after the lock. The locked count above stays as counted. --}}
                <x-banner :tone="'warning'">
                    <h2 class="font-bold">{{ __('Received after closing') }}</h2>
                    <dl class="{{ $rows }} mt-1 items-center">
                        <dt>{{ __('Cash sales') }} ({{ angka($late['count']) }})</dt><dd>{{ rupiah($late['total']) }}</dd>
                        <dt>{{ __('Difference including these') }}</dt><dd><x-selisih :amount="$closing->cash_variance - $late['total']" /></dd>
                    </dl>
                </x-banner>
            @endif

            <section class="tk-card flex flex-col gap-2 px-4.5 py-4">
                <h2 class="sr-only">{{ __('Cash') }}</h2>
                <dl class="{{ $rows }}">
                    <dt class="text-fg-muted">{{ __('Opening float') }}</dt><dd>{{ rupiah($closing->opening_float) }}</dd>
                    <dt class="text-fg-muted">{{ __('Cash sales') }}</dt><dd>{{ rupiah($totals['tunai']) }}</dd>
                    <dt class="text-fg-muted">{{ __('Refund money') }}</dt><dd>−{{ rupiah($totals['refunds']) }}</dd>
                </dl>
                <dl class="{{ $rows }} border-t border-line pt-2 font-bold">
                    <dt>{{ __('Expected cash') }}</dt><dd>{{ rupiah($closing->expected_cash) }}</dd>
                </dl>
            </section>

            <section class="tk-card flex flex-col gap-2 px-4.5 py-4">
                <div class="flex items-center justify-between gap-3"><h2 class="font-bold">{{ __('QRIS') }}</h2><x-selisih :amount="$closing->qris_difference" /></div>
                <dl class="{{ $rows }}">
                    <dt class="text-fg-muted">{{ __('Recorded at the till') }}</dt><dd>{{ rupiah($closing->qris_pos_total) }}</dd>
                    <dt class="text-fg-muted">{{ __('In the merchant app') }}</dt><dd>{{ $closing->qris_merchant_total === null ? '—' : rupiah($closing->qris_merchant_total) }}</dd>
                </dl>
                @if ($closing->qris_recorded_at)
                    <p class="text-body-sm text-fg-muted">{{ __('QRIS total recorded by :name, :time.', ['name' => $closing->qrisRecordedBy->name, 'time' => waktu($closing->qris_recorded_at, $timeZone)]) }}</p>
                @endif
                @if ($owner)
                    <form wire:submit="saveMerchantQris" class="mt-1 flex flex-col items-start gap-3 border-t border-line pt-3 *:first:w-full">
                        <x-field name="qris_merchant_total" money :label="__('QRIS total in the merchant app')" wire:model="qris_merchant_total" inputmode="numeric" autocomplete="off" />
                        <button type="submit" class="tk-btn tk-btn--secondary">{{ __('Save') }}</button>
                    </form>
                @endif
            </section>

            <section class="tk-card px-4.5 py-4">
                <h2 class="sr-only">{{ __('Sales') }}</h2>
                <dl class="{{ $rows }}">
                    <dt class="text-fg-muted">{{ $isToday ? __('Omzet today') : __('Omzet') }}</dt><dd>{{ rupiah($totals['omzet']) }}</dd>
                    <dt class="text-fg-muted">{{ __('Sales count') }}</dt><dd>{{ angka($totals['sales']) }}</dd>
                </dl>
            </section>

            @if ($gaps > 0 || $rejected > 0)
                {{-- Ruling M4-14: offline sales still needing the Owner. Only the Owner has the pages, so a Kasir sees the counts alone. --}}
                <x-banner :tone="'warning'">
                    <h2 class="font-bold">{{ __('Needs the Owner') }}</h2>
                    @foreach (array_filter([
                        'stock.gaps' => $gaps > 0 ? \App\Support\ReviewNotices::gapsText($gaps) : null,
                        'sales.rejected' => $rejected > 0 ? \App\Support\ReviewNotices::rejectedText($rejected) : null,
                    ]) as $route => $text)
                        <p class="flex flex-wrap items-center justify-between gap-x-3">
                            {{ $text }}
                            @if ($owner)
                                <a href="{{ route($route) }}" class="inline-flex min-h-11 items-center font-bold underline underline-offset-4">{{ __('Review') }}</a>
                            @endif
                        </p>
                    @endforeach
                </x-banner>
            @endif

            <div class="flex flex-col gap-1 text-[13px] text-fg-muted">
                @if ($closing->note)
                    <p class="whitespace-pre-line">{{ __('Note') }}: {{ $closing->note }}</p>
                @endif
                <p>{{ __('Locked by :name, :time.', ['name' => $closing->countedBy->name, 'time' => $closing->closedTime()]) }}</p>
            </div>

            @if ($owner)
                <button type="button" wire:click="confirmReopen" class="tk-btn tk-btn--ghost self-start text-danger">{{ __('Reopen closing') }}</button>
            @endif

            <div class="sticky -bottom-4 z-10 -mx-4 mt-auto -mb-4 flex flex-col gap-2 bg-surface px-4 pt-3 shadow-sheet {{ $owner ? 'pb-3.5 lg:static lg:m-0 lg:bg-transparent lg:p-0 lg:shadow-none' : 'pb-[calc(14px+var(--safe-bottom))]' }}">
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
                        class="tk-btn tk-btn--primary tk-btn--lg tk-btn--block">
                        <x-icon.message-circle class="ic-sm" />{{ __('Send summary to the Owner') }}
                    </button>
                @else
                    <x-banner>{{ __('Add the Owner WhatsApp number in Settings to send the summary.') }}</x-banner>
                @endif
                <a href="{{ route('pos') }}" class="tk-btn tk-btn--ghost tk-btn--block">{{ __('Continue selling') }}</a>
            </div>
        </div>

        @if ($reopening)
            <x-confirm-sheet :title="__('Reopen this closing?')" :confirm="__('Reopen closing')" action="reopen">
                <p class="mb-4">{{ __('The count stays on record. A new count is needed after reopening.') }}</p>
                <x-field name="reopen_reason" :label="__('Reason')" wire:model="reopen_reason" autocomplete="off" />
            </x-confirm-sheet>
        @endif
    @endif
</div>
