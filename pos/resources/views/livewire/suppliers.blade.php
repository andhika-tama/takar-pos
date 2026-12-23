<div class="flex flex-col gap-4">
    <x-page-head :title="__('Restock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0 {{ $showForm ? 'hidden' : 'lg:hidden' }}">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Add supplier') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    @error('delete')
        <x-banner :tone="'danger'">{{ $message }}</x-banner>
    @enderror

    <x-list-form :open="$showForm" :editing="(bool) $editingId" :title="$editingId ? __('Edit supplier') : __('Add supplier')"
        class="xl:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
        <x-slot:list>
            <section class="tk-card overflow-hidden">
                @if ($suppliers->isEmpty())
                    <p class="p-5 text-body text-fg-muted">{{ __('No suppliers yet.') }}</p>
                @else
                    <div class="tk-card__head"><h2 class="tk-card__title">{{ __(':count suppliers', ['count' => angka($suppliers->count())]) }}</h2></div>
                    {{-- Stacked rows on phones, a real table from 1024 px. --}}
                    <table class="tk-table max-lg:block">
                        <thead class="max-lg:hidden">
                            <tr>
                                <th scope="col">{{ __('Supplier') }}</th>
                                <th scope="col">{{ __('WhatsApp') }}</th>
                                <th scope="col">{{ __('Delivery time') }}</th>
                                <th scope="col">{{ __('Minimum per product') }}</th>
                                <th scope="col" class="r">{{ __('Products') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="max-lg:block">
                            @foreach ($suppliers as $supplier)
                                <tr wire:key="supplier-{{ $supplier->id }}" class="max-lg:flex max-lg:flex-wrap max-lg:items-center max-lg:gap-x-3 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-2 *:max-lg:border-0 *:max-lg:p-0">
                                    <td class="max-lg:min-w-0 max-lg:flex-1">
                                        <span class="block font-semibold">{{ $supplier->name }}</span>
                                        {{-- Why there is no delete button, when the product count does not say it. --}}
                                        @if ($supplier->products_count === 0 && $supplier->purchase_receipts_exists)
                                            <span class="block text-body-sm text-fg-muted">{{ __('Has goods received, cannot be deleted') }}</span>
                                        @elseif ($supplier->products_count > 0 && $supplier->active_count === 0)
                                            <span class="block text-body-sm text-fg-muted">{{ __('Used by inactive products, cannot be deleted') }}</span>
                                        @endif
                                    </td>
                                    <td class="max-lg:order-2 max-lg:basis-full max-lg:text-body-sm max-lg:text-fg-muted">{{ $supplier->whatsapp ? \App\Rules\WhatsAppNumber::local($supplier->whatsapp) : __('No WhatsApp number') }}</td>
                                    <td class="max-lg:order-3 max-lg:text-body-sm max-lg:text-fg-muted">{{ $supplier->lead_time_days === null ? __('Lead time not set') : __(':days days', ['days' => $supplier->lead_time_days]) }}</td>
                                    <td class="max-lg:order-3 max-lg:text-body-sm max-lg:text-fg-muted"><span class="lg:hidden">{{ __('Min.') }}</span> {{ angka($supplier->min_order_qty) }}</td>
                                    <td class="r max-lg:order-3 max-lg:text-body-sm max-lg:text-fg-muted">{{ angka($supplier->active_count) }} <span class="lg:hidden">{{ __('products') }}</span></td>
                                    <td class="max-lg:order-1">
                                        <div class="flex justify-end gap-1">
                                            <button type="button" wire:click="edit({{ $supplier->id }})" aria-label="{{ __('Edit :name', ['name' => $supplier->name]) }}" class="tk-iconbtn tk-iconbtn--plain">
                                                <x-icon.pencil class="ic-sm" />
                                            </button>
                                            {{-- A supplier any product still uses, even an inactive one, cannot be deleted. --}}
                                            @if ($supplier->products_count === 0 && ! $supplier->purchase_receipts_exists)
                                                <button type="button" wire:click="confirmDelete({{ $supplier->id }})" aria-label="{{ __('Delete :name', ['name' => $supplier->name]) }}" class="tk-iconbtn tk-iconbtn--plain text-fg-muted">
                                                    <x-icon.trash-2 class="ic-sm" />
                                                </button>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>
        </x-slot:list>

        <x-field name="name" :label="__('Name')" wire:model="name" autocomplete="off" wire:key="supplier-name-{{ $editingId }}"
            x-init="if ({{ $editingId ? 'true' : 'false' }}) $el.focus()" />
        <x-field name="whatsapp" type="tel" :label="__('WA number (optional)')" wire:model="whatsapp" autocomplete="off" placeholder="0812 3456 7890" />
        <div class="grid grid-cols-2 items-start gap-3">
            <x-field name="lead_time_days" :label="__('Delivery time, days')" wire:model="lead_time_days" inputmode="numeric" autocomplete="off" placeholder="1" />
            <x-field name="min_order_qty" :label="__('Order at least')" :hint="__('In purchase units, per product')" wire:model="min_order_qty" inputmode="numeric" autocomplete="off" />
        </div>
        <p class="text-body-sm text-fg-muted">{{ __('The delivery time is used to work out when to order before stock runs out.') }}</p>

        <x-slot:footer>
            <button type="submit" class="tk-btn tk-btn--primary tk-btn--block flex-1">{{ __('Save') }}</button>
        </x-slot:footer>
    </x-list-form>

    @if ($confirming)
        <x-confirm-sheet :title="__('Delete :name?', ['name' => $confirming->name])" :confirm="__('Delete')" :action="'delete('.$confirming->id.')'">
            {{ __('This cannot be undone.') }}
        </x-confirm-sheet>
    @endif
</div>
