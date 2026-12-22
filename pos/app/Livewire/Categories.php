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

    /**
     * Shows the form on a phone. A new row keeps what is in it, as a narrowed window may already hold typed text; a row
     * being edited is emptied, or saving would rename it.
     */
    public function create(): void
    {
        if ($this->editingId !== null) {
            $this->clear();
        }
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $category = Category::findOrFail($id);

        $this->clear();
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

        $this->clear();
        session()->flash('notice', __(':name saved.', ['name' => $data['name']]));
    }

    /** Closes the delete sheet if one is open, leaving the form beside it; otherwise empties and closes the form. */
    public function cancel(): void
    {
        if ($this->confirmingId !== null) {
            $this->confirmingId = null;

            return;
        }

        $this->clear();
    }

    public function confirmDelete(int $id): void
    {
        $this->confirmingId = Category::findOrFail($id)->id;
    }

    public function delete(int $id): void
    {
        $category = Category::findOrFail($id);
        $this->confirmingId = null;
        $this->resetErrorBag('delete');

        if ($category->products()->exists()) {
            $this->addError('delete', __(':name is still used by products, so it cannot be deleted.', ['name' => $category->name]));

            return;
        }

        $category->delete();

        if ($this->editingId === $id) {
            $this->cancel();
        }
    }

    public function render(): View
    {
        return view('livewire.categories', [
            'categories' => Category::withCount(['products', 'products as active_count' => fn ($query) => $query->whereNull('deactivated_at')])
                ->orderBy('name')->get(),
            'confirming' => $this->confirmingId ? Category::findOrFail($this->confirmingId) : null,
        ])->title(__('Categories'));
    }

    /** Empties the whole form and closes any sheet, so nothing typed for one row is saved to another. */
    private function clear(): void
    {
        $this->reset();
        $this->resetValidation();
    }
}
