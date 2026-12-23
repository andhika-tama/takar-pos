<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0 {{ $showForm ? 'hidden' : 'lg:hidden' }}">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Add category') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    @error('delete')
        <x-banner :tone="'danger'">{{ $message }}</x-banner>
    @enderror

    <x-list-form :open="$showForm" :editing="(bool) $editingId" :title="$editingId ? __('Edit category') : __('Add category')"
        class="lg:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
        <x-slot:list>
            <section class="tk-card overflow-hidden">
                @if ($categories->isEmpty())
                    <p class="p-5 text-body text-fg-muted">{{ __('No categories yet.') }}</p>
                @else
                    <div class="tk-card__head"><h2 class="tk-card__title">{{ __(':count categories', ['count' => angka($categories->count())]) }}</h2></div>
                    {{-- Stacked rows on phones, a real table from 1024 px. --}}
                    <table class="tk-table max-lg:block">
                        <thead class="max-lg:hidden">
                            <tr>
                                <th scope="col">{{ __('Name') }}</th>
                                <th scope="col">{{ __('Products') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="max-lg:block">
                            @foreach ($categories as $category)
                                <tr wire:key="category-{{ $category->id }}" class="max-lg:flex max-lg:items-center max-lg:gap-3 max-lg:border-t max-lg:border-line max-lg:px-5 max-lg:py-2 *:max-lg:border-0 *:max-lg:p-0">
                                    <td class="font-bold max-lg:min-w-0 max-lg:flex-1">
                                        {{ $category->name }}
                                        {{-- Why there is no delete button, when the product count does not say it. --}}
                                        @if ($category->products_count > 0 && $category->active_count === 0)
                                            <span class="block text-body-sm font-normal text-fg-muted">{{ __('Used by inactive products, cannot be deleted') }}</span>
                                        @endif
                                    </td>
                                    <td class="text-fg-muted">{{ __(':count products', ['count' => angka($category->active_count)]) }}</td>
                                    <td>
                                        <div class="flex justify-end gap-1">
                                            <button type="button" wire:click="edit({{ $category->id }})" aria-label="{{ __('Edit :name', ['name' => $category->name]) }}" class="tk-iconbtn tk-iconbtn--plain">
                                                <x-icon.pencil class="ic-sm" />
                                            </button>
                                            {{-- A category any product still uses, even an inactive one, cannot be deleted. --}}
                                            @if ($category->products_count === 0)
                                                <button type="button" wire:click="confirmDelete({{ $category->id }})" aria-label="{{ __('Delete :name', ['name' => $category->name]) }}" class="tk-iconbtn tk-iconbtn--plain text-fg-muted">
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

        <x-field name="name" :label="__('Category name')" wire:model="name" autocomplete="off" :placeholder="__('e.g. Snacks')" wire:key="category-name-{{ $editingId }}"
            x-init="if ({{ $editingId ? 'true' : 'false' }}) $el.focus()" />
        <p class="text-body-sm text-fg-muted">{{ __('Categories appear as choices above the till product list.') }}</p>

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
