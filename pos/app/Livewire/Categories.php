<?php

namespace App\Livewire;

use App\Models\Category;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** CAT-1: product categories. A category still used by a product cannot be deleted. */
class Categories extends Component
{
    public string $name = '';

    #[Locked]
    public bool $showForm = false;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $confirmingId = null;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function create(): void
    {
        $this->cancel();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $category = Category::findOrFail($id);

        $this->cancel();
        $this->name = $category->name;
        $this->editingId = $category->id;
        $this->showForm = true;
    }

    public function save(): void
    {
        $data = $this->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('categories')->ignore($this->editingId)],
        ]);

        Category::updateOrCreate(['id' => $this->editingId], $data);

        $this->cancel();
    }

    public function cancel(): void
    {
        $this->reset();
        $this->resetValidation();
    }

    public function confirmDelete(int $id): void
    {
        $this->confirmingId = Category::findOrFail($id)->id;
    }

    public function delete(int $id): void
    {
        $category = Category::findOrFail($id);
        $this->cancel();

        if ($category->products()->exists()) {
            $this->addError('delete', __(':name is still used by products, so it cannot be deleted.', ['name' => $category->name]));

            return;
        }

        $category->delete();
    }

    public function render(): View
    {
        return view('livewire.categories', [
            'categories' => Category::withCount(['products', 'products as active_count' => fn ($query) => $query->whereNull('deactivated_at')])
                ->orderBy('name')->get(),
            'confirming' => $this->confirmingId ? Category::findOrFail($this->confirmingId) : null,
        ])->title(__('Categories'));
    }
}
