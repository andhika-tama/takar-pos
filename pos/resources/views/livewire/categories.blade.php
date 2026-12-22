<div class="flex flex-col gap-4">
    <x-page-head :title="__('Stock')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tk-btn tk-btn--primary max-lg:size-11 max-lg:px-0">
                <x-icon.plus class="ic-sm" /><span class="max-lg:sr-only">{{ __('Add category') }}</span>
            </button>
        </x-slot:actions>
    </x-page-head>

    @error('delete')
        <p role="alert" class="flex items-start gap-2 rounded-md bg-danger-subtle p-3 text-body text-danger">
            <x-icon.circle-x class="mt-0.5 size-5 shrink-0" />{{ $message }}
        </p>
    @enderror

    @if ($categories->isEmpty())
        <p class="text-body text-fg-muted">{{ __('No categories yet.') }}</p>
    @else
        {{-- Stacked rows on phones, a real table from 1024 px. --}}
        <table class="w-full bg-surface">
            <thead class="sr-only lg:not-sr-only">
                <tr class="bg-surface-muted text-left text-body-sm">
                    <th scope="col" class="h-11 px-4">{{ __('Name') }}</th>
                    <th scope="col" class="px-4 text-right">{{ __('Products') }}</th>
                    <th scope="col" class="px-4"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($categories as $category)
                    <tr wire:key="category-{{ $category->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 p-4 lg:table-row lg:p-0">
                        <td class="w-full text-label lg:h-11 lg:w-auto lg:px-4">{{ $category->name }}</td>
                        <td class="text-body-sm text-fg-muted tabular-nums lg:px-4 lg:text-right">{{ __(':count products', ['count' => $category->products_count]) }}</td>
                        <td class="w-full lg:w-auto lg:px-4 lg:py-1">
                            <div class="flex gap-2 lg:justify-end">
                                <button type="button" wire:click="edit({{ $category->id }})"
                                    class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                    {{ __('Edit') }}
                                </button>
                                {{-- A category in use cannot be deleted; the product count above says why. --}}
                                @if ($category->products_count === 0)
                                    <button type="button" wire:click="confirmDelete({{ $category->id }})"
                                        class="h-12 rounded-md border border-line-strong bg-surface px-4 text-label text-fg active:bg-surface-muted lg:h-10">
                                        {{ __('Delete') }}
                                    </button>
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
        <form wire:submit="save" role="dialog" aria-modal="true" aria-labelledby="category-form-title"
            x-trap.noscroll="true" x-on:keydown.escape.window="$wire.cancel()"
            class="fixed inset-0 z-40 flex flex-col bg-surface lg:left-auto lg:w-120 lg:border-l lg:border-line-strong">
            <div class="flex h-14 shrink-0 items-center gap-2 border-b border-line px-2">
                <button type="button" wire:click="cancel" aria-label="{{ __('Back') }}" class="grid size-11 place-items-center rounded-md">
                    <x-icon.arrow-left class="size-6" />
                </button>
                <h2 id="category-form-title" class="text-title">{{ $editingId ? __('Edit category') : __('Add category') }}</h2>
            </div>

            <div class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
                <x-field name="name" :label="__('Name')" wire:model="name" autocomplete="off" />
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
