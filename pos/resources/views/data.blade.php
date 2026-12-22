{{-- DATA-1, OPS-3 (REDESIGN.md 7.8): the last good backup with its download, a warning when it is older than 48 hours, and the exports. --}}
<x-layouts::app :title="__('Data & backups')">
    <div class="flex flex-col gap-4 lg:gap-6">
        <x-page-head :title="__('Settings')" />

        <div class="flex max-w-215 flex-col gap-4">
            <section class="tk-card overflow-hidden" aria-labelledby="backup-title">
                <div class="tk-card__head"><h2 id="backup-title" class="tk-card__title">{{ __('Automatic backup') }}</h2></div>
                <div class="flex flex-col gap-4 px-5 pt-1 pb-5">
                    {{-- With no backup at all, the row below says so. --}}
                    @if ($warning && $lastAt)
                        <x-banner :tone="'warning'">{{ $warning }}</x-banner>
                    @endif
                    <div class="flex flex-wrap items-center gap-3.5">
                        <span class="tk-attn__icon {{ $warning ? 'tk-attn__icon--warning' : 'bg-success-subtle text-success' }}">
                            @if ($warning)
                                <x-icon.triangle-alert class="ic-sm" />
                            @else
                                <x-icon.circle-check class="ic-sm" />
                            @endif
                        </span>
                        <div class="min-w-0 flex-1 basis-44">
                            <b class="block">{{ $lastAt ? __('Last backup: :time', ['time' => waktu($lastAt, $timeZone)]) : $warning }}</b>
                            <span class="block text-body-sm text-fg-muted">
                                {{-- A disabled button says why. --}}
                                @if ($backupSize)
                                    {{ $backupSize }} · {{ __('Made every night on the shop server.') }}
                                @else
                                    {{ __('One is made every night.') }}
                                @endif
                            </span>
                        </div>
                        @if ($backupSize)
                            <a href="{{ route('data.backup') }}" class="tk-btn tk-btn--secondary"><x-icon.download class="ic-sm" />{{ __('Download the latest backup') }}</a>
                        @else
                            <button type="button" disabled class="tk-btn tk-btn--secondary"><x-icon.download class="ic-sm" />{{ __('Download the latest backup') }}</button>
                        @endif
                    </div>
                    <x-banner>{{ __('Keep a copy of the backup off the server (a flash drive or Google Drive) at least once a week. If the server breaks, the backups on it are lost too.') }}</x-banner>
                </div>
            </section>

            <section class="tk-card overflow-hidden" aria-labelledby="export-title">
                <div class="tk-card__head"><h2 id="export-title" class="tk-card__title">{{ __('Export data') }}</h2></div>
                <ul class="px-5 pb-1">
                    <li class="flex flex-wrap items-center gap-3.5 border-t border-line py-4">
                        <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.download class="ic-sm" /></span>
                        <span class="min-w-0 flex-1 basis-44">
                            <b class="block">{{ __('All data (CSV)') }}</b>
                            <span class="block text-body-sm text-fg-muted">{{ __(':count tables in one ZIP, made when you download. Passwords and sign-in tokens are left out.', ['count' => angka($tables)]) }}</span>
                        </span>
                        <a href="{{ route('data.csv') }}" class="tk-btn tk-btn--secondary"><x-icon.download class="ic-sm" />{{ __('Download ZIP') }}</a>
                    </li>
                    <li class="flex flex-wrap items-center gap-3.5 border-t border-line py-4">
                        <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.receipt class="ic-sm" /></span>
                        <span class="min-w-0 flex-1 basis-44">
                            <b class="block">{{ __('Sales (Excel)') }}</b>
                            <span class="block text-body-sm text-fg-muted">{{ __('Choose the date range under Sales › History.') }}</span>
                        </span>
                        <a href="{{ route('sales.index') }}" class="tk-btn tk-btn--ghost">{{ __('Open history') }}</a>
                    </li>
                    <li class="flex flex-wrap items-center gap-3.5 border-t border-line py-4">
                        <span class="tk-attn__icon tk-attn__icon--neutral"><x-icon.package class="ic-sm" /></span>
                        <span class="min-w-0 flex-1 basis-44">
                            <b class="block">{{ __('Stock (Excel)') }}</b>
                            <span class="block text-body-sm text-fg-muted">{{ __('Every product with today\'s stock, cost and sell price.') }}</span>
                        </span>
                        <a href="{{ route('exports.stock') }}" class="tk-btn tk-btn--secondary"><x-icon.download class="ic-sm" />{{ __('Download') }}</a>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</x-layouts::app>
