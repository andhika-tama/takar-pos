<div class="flex flex-col gap-4 lg:gap-6">
    <x-page-head :title="__('Settings')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0 {{ $showForm ? 'hidden' : 'lg:hidden' }}">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Add kasir') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    <x-list-form :open="$showForm" :editing="(bool) $editingId" :title="$editingId ? __('Edit kasir') : __('Add kasir')"
        class="lg:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
        <x-slot:list>
            <section class="tk-card overflow-hidden">
                @if ($kasirs->isEmpty())
                    <p class="p-5 text-body text-fg-muted">{{ __('No kasir accounts yet.') }}</p>
                @else
                    <div class="tk-card__head"><h2 class="tk-card__title">{{ __(':count kasir', ['count' => angka($kasirs->count())]) }}</h2></div>
                    {{-- Stacked rows on phones, a real table from 1024 px. --}}
                    <table class="tk-table max-lg:block">
                        <thead class="max-lg:hidden">
                            <tr>
                                <th scope="col">{{ __('Kasir') }}</th>
                                <th scope="col">{{ __('Status') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="max-lg:block">
                            @foreach ($kasirs as $kasir)
                                <tr wire:key="kasir-{{ $kasir->id }}" class="max-lg:flex max-lg:flex-wrap max-lg:items-center max-lg:gap-x-3 max-lg:gap-y-2 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-3 *:max-lg:border-0 *:max-lg:p-0">
                                    <td class="max-lg:min-w-0 max-lg:flex-1">
                                        <span class="block font-semibold">{{ $kasir->name }}</span>
                                        <span class="block text-body-sm text-fg-muted">{{ $kasir->username }}</span>
                                    </td>
                                    <td>
                                        @if ($kasir->active)
                                            <span class="tk-badge tk-badge--success"><x-icon.check class="ic-xs" />{{ __('Active') }}</span>
                                        @else
                                            <span class="tk-badge tk-badge--neutral"><x-icon.info class="ic-xs" />{{ __('Inactive') }}</span>
                                        @endif
                                    </td>
                                    <td class="max-lg:basis-full">
                                        <div class="flex justify-end gap-2">
                                            <button type="button" wire:click="edit({{ $kasir->id }})" class="tk-btn tk-btn--secondary h-11">{{ __('Edit') }}</button>
                                            @if ($kasir->active)
                                                <button type="button" wire:click="confirmDeactivate({{ $kasir->id }})" class="tk-btn tk-btn--secondary h-11">{{ __('Deactivate') }}</button>
                                            @else
                                                <button type="button" wire:click="activate({{ $kasir->id }})" class="tk-btn tk-btn--secondary h-11">{{ __('Activate') }}</button>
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

        <x-field name="name" :label="__('Name')" wire:model="name" autocomplete="off" :placeholder="__('e.g. Rina')" wire:key="kasir-name-{{ $editingId }}"
            x-init="if ({{ $editingId ? 'true' : 'false' }}) $el.focus()" />
        <x-field name="username" :label="__('Username')" :hint="__('Used to sign in. Lowercase, no spaces.')" wire:model="username" autocomplete="off" autocapitalize="none" :placeholder="__('e.g. rina')" />
        <x-field name="password" type="password" :label="$editingId ? __('New password (optional)') : __('Password')" :hint="__('At least 8 characters.')"
            wire:model="password" autocomplete="new-password" />
        <p class="text-body-sm text-fg-muted">{{ __('A Kasir can only sell and close the day. Settings, stock and reports are for the Owner.') }}</p>

        <x-slot:footer>
            <button type="submit" class="tk-btn tk-btn--primary tk-btn--block flex-1">{{ __('Save kasir') }}</button>
        </x-slot:footer>
    </x-list-form>

    @if ($confirming)
        <x-confirm-sheet :title="__('Deactivate :name?', ['name' => $confirming->name])" :confirm="__('Deactivate')" :action="'deactivate('.$confirming->id.')'">
            {{ __(':name is signed out and can no longer sign in. You can activate the account again later.', ['name' => $confirming->name]) }}
        </x-confirm-sheet>
    @endif
</div>
