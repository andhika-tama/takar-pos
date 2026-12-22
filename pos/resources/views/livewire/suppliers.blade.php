<div class="flex flex-col gap-4">
    <x-page-head :title="__('Restock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Add supplier') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    @error('delete')
        <p role="alert" class="flex items-start gap-2 rounded-md bg-danger-subtle p-3 text-body text-danger">
            <x-icon.circle-x class="mt-0.5 size-5 shrink-0" />{{ $message }}
        </p>
    @enderror

    @if ($suppliers->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No suppliers yet.') }}</p>
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. --}}
        <table class="w-full bg-surface">
            <thead class="sr-only lg:not-sr-only">
                <tr class="bg-surface-muted text-left text-body-sm">
                    <th scope="col" class="h-11 px-4">{{ __('Name') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Lead time') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Minimum order') }}</th>
                    <th scope="col" class="px-4">{{ __('WhatsApp') }}</th>
                    <th scope="col" class="px-4"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($suppliers as $supplier)
                    <tr wire:key="supplier-{{ $supplier->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 p-4 lg:table-row lg:p-0">
                        <td class="w-full text-label lg:h-11 lg:w-auto lg:px-4">{{ $supplier->name }}</td>
                        <td class="text-body-sm text-fg-muted tabular-nums lg:px-4 lg:text-right">
                            {{ $supplier->lead_time_days === null ? __('Lead time not set') : __(':days days lead time', ['days' => $supplier->lead_time_days]) }}
                        </td>
                        <td class="text-body-sm text-fg-muted tabular-nums lg:px-4 lg:text-right">{{ __('Min. :qty', ['qty' => angka($supplier->min_order_qty)]) }}</td>
                        <td class="text-body-sm text-fg-muted tabular-nums lg:px-4">{{ $supplier->whatsapp }}</td>
                        <td class="w-full lg:w-auto lg:px-4 lg:py-1">
                            <div class="flex gap-2 lg:justify-end">
                                <button type="button" wire:click="edit({{ $supplier->id }})"
                                    class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                    {{ __('Edit') }}
                                </button>
                                @if ($supplier->products_count === 0 && ! $supplier->purchase_receipts_exists)
                                    <button type="button" wire:click="confirmDelete({{ $supplier->id }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                        {{ __('Delete') }}
                                    </button>
                                @else
                                    <span class="self-center text-body-sm text-fg-muted">{{ $supplier->products_count ? __(':count products', ['count' => $supplier->products_count]) : __('Has goods received') }}</span>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($showForm)
        <div class="fixed inset-0 z-30 hidden bg-scrim lg:block"></div>
        <form wire:submit="save" role="dialog" aria-modal="true" aria-labelledby="supplier-form-title"
            x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancel()"
            class="fixed inset-0 z-40 flex flex-col bg-surface lg:left-auto lg:w-120 lg:border-l lg:border-line-strong">
            <div class="flex h-14 shrink-0 items-center gap-2 border-b border-line px-2">
                <button type="button" wire:click="cancel" aria-label="{{ __('Back') }}" class="grid size-11 place-items-center rounded-md">
                    <x-icon.arrow-left class="size-6" />
                </button>
                <h2 id="supplier-form-title" class="text-title">{{ $editingId ? __('Edit supplier') : __('Add supplier') }}</h2>
            </div>

            <div class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
                <x-field name="name" :label="__('Name')" wire:model="name" autocomplete="off" />
                <x-field name="lead_time_days" :label="__('Lead time in days (optional)')" wire:model="lead_time_days" inputmode="numeric" autocomplete="off" />
                <x-field name="min_order_qty" :label="__('Minimum order, in purchase units')" wire:model="min_order_qty" inputmode="numeric" autocomplete="off" />
                <x-field name="whatsapp" type="tel" :label="__('WhatsApp number (optional)')" wire:model="whatsapp" autocomplete="off" />
            </div>

            <div class="shrink-0 border-t border-line bg-surface pb-safe shadow-sheet">
                <div class="flex h-20 items-center px-4">
                    <button type="submit" class="h-12 w-full rounded-md bg-primary px-4 text-label text-on-primary active:bg-primary-strong">
                        {{ __('Save') }}
                    </button>
                </div>
            </div>
        </form>
    @endif

    @if ($confirming)
        <x-confirm-sheet :title="__('Delete :name?', ['name' => $confirming->name])" :confirm="__('Delete')" :action="'delete('.$confirming->id.')'">
            {{ __('This cannot be undone.') }}
        </x-confirm-sheet>
    @endif
</div>
