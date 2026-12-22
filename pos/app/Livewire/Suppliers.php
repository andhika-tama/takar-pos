<?php

namespace App\Livewire;

use App\Models\Supplier;
use App\Rules\WhatsAppNumber;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** CAT-1, CAT-3: suppliers with lead time, minimum order and an optional WhatsApp number. */
class Suppliers extends Component
{
    public string $name = '';

    public $lead_time_days = '';

    public $min_order_qty = 1;

    public string $whatsapp = '';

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

    /** As Categories::create(): a new row keeps what is in it, a row being edited is emptied. */
    public function create(): void
    {
        if ($this->editingId !== null) {
            $this->clear();
        }
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $supplier = Supplier::findOrFail($id);

        $this->clear();
        $this->fill([
            'name' => $supplier->name,
            'lead_time_days' => $supplier->lead_time_days ?? '',
            'min_order_qty' => $supplier->min_order_qty,
            'whatsapp' => $supplier->whatsapp ?? '',
        ]);
        $this->editingId = $supplier->id;
        $this->showForm = true;
    }

    public function save(): void
    {
        $data = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'min_order_qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'whatsapp' => ['nullable', 'string', new WhatsAppNumber],
        ]);

        $data['lead_time_days'] = $data['lead_time_days'] === '' ? null : $data['lead_time_days'];
        $data['whatsapp'] = $data['whatsapp'] ? WhatsAppNumber::normalize($data['whatsapp']) : null;
        Supplier::updateOrCreate(['id' => $this->editingId], $data);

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
        $this->confirmingId = Supplier::findOrFail($id)->id;
    }

    public function delete(int $id): void
    {
        $supplier = Supplier::findOrFail($id);
        $this->confirmingId = null;
        $this->resetErrorBag('delete');

        if ($supplier->products()->exists()) {
            $this->addError('delete', __(':name is still used by products, so it cannot be deleted.', ['name' => $supplier->name]));

            return;
        }

        if ($supplier->purchaseReceipts()->exists()) {
            $this->addError('delete', __(':name has goods received, so it cannot be deleted.', ['name' => $supplier->name]));

            return;
        }

        if ($supplier->supplierOrders()->exists()) {
            $this->addError('delete', __(':name has supplier orders, so it cannot be deleted.', ['name' => $supplier->name]));

            return;
        }

        $supplier->delete();

        if ($this->editingId === $id) {
            $this->cancel();
        }
    }

    public function render(): View
    {
        return view('livewire.suppliers', [
            'suppliers' => Supplier::withCount(['products', 'products as active_count' => fn ($query) => $query->whereNull('deactivated_at')])
                ->withExists('purchaseReceipts')->orderBy('name')->get(),
            'confirming' => $this->confirmingId ? Supplier::findOrFail($this->confirmingId) : null,
        ])->title(__('Suppliers'));
    }

    /** Empties the whole form and closes any sheet, so nothing typed for one row is saved to another. */
    private function clear(): void
    {
        $this->reset();
        $this->resetValidation();
    }
}
