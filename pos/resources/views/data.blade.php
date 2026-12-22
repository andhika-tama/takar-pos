{{-- DATA-1, OPS-3 (DESIGN.md "Data and backups"): a plain list of the two downloads, the last good backup in text-body, and a
     warning notice when it is older than 48 hours. --}}
<x-layouts::app :title="__('Data & backups')">
    <div class="flex flex-col gap-6">
        <x-page-head :title="__('Settings')" />

        @if ($warning)
            <p class="flex items-start gap-2 rounded-md bg-warning-subtle p-3 text-body text-warning">
                <x-icon.triangle-alert class="mt-0.5 size-5 shrink-0" />{{ $warning }}
            </p>
        @endif

        @if ($lastAt)
            <p class="text-body tabular-nums">{{ __('Last backup: :time', ['time' => waktu($lastAt, $timeZone)]) }}</p>
        @endif

        <ul class="divide-y divide-line rounded-lg bg-surface">
            <li>
                @if ($backupSize)
                    <a href="{{ route('data.backup') }}" class="flex min-h-12 items-start gap-3 p-4 focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary active:bg-surface-muted">
                        <x-icon.download class="mt-0.5 size-5 shrink-0 text-primary" />
                        <span class="flex flex-col gap-1">
                            <span class="text-label text-primary">{{ __('Download the latest backup') }}</span>
                            <span class="text-body-sm text-fg-muted tabular-nums">{{ $backupSize }} · {{ waktu($lastAt, $timeZone) }}</span>
                        </span>
                    </a>
                @else
                    {{-- Disabled rows show why (DESIGN.md buttons, P6). --}}
                    <div aria-disabled="true" class="flex items-start gap-3 p-4 text-fg-muted">
                        <x-icon.download class="mt-0.5 size-5 shrink-0" />
                        <span class="flex flex-col gap-1">
                            <span class="text-label">{{ __('Download the latest backup') }}</span>
                            <span class="text-body-sm">{{ __('No backup yet. One is made every night.') }}</span>
                        </span>
                    </div>
                @endif
            </li>
            <li>
                <a href="{{ route('data.csv') }}" class="flex min-h-12 items-start gap-3 p-4 focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-primary active:bg-surface-muted">
                    <x-icon.download class="mt-0.5 size-5 shrink-0 text-primary" />
                    <span class="flex flex-col gap-1">
                        <span class="text-label text-primary">{{ __('Download all data (CSV)') }}</span>
                        <span class="text-body-sm text-fg-muted tabular-nums">{{ __(':count tables, ZIP · made when you download', ['count' => angka($tables)]) }}</span>
                    </span>
                </a>
            </li>
        </ul>

        <p class="text-body-sm text-fg-muted">{{ __('Password hashes and sign-in tokens are left out of the CSV files.') }}</p>
    </div>
</x-layouts::app>
