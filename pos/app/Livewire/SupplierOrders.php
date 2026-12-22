<?php

namespace App\Livewire;

use App\Actions\MarkOrderOrdered;
use App\Models\ShopSetting;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderItem;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** ORD-1, ORD-3: draft supplier orders, one open at a time, then the last ordered ones, which are final. */
class SupplierOrders extends Component
{
    #[Locked]
    public ?int $supplierId = null;

    /** The draft the confirm sheet is open for, and what it will do: 'order' or 'discard'. */
    #[Locked]
    public ?int $confirmingId = null;

    #[Locked]
    public ?string $confirmingKind = null;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    /** "Buat pesanan" on the advice page names the supplier whose draft to open. */
    public function mount(): void
    {
        $this->supplierId = filter_var(request()->query('supplier'), FILTER_VALIDATE_INT) ?: null;
    }

    public function select(int $supplierId): void
    {
        $this->cancel();
        $this->supplierId = $supplierId;
        $this->dispatch('draft-opened');
    }

    public function setQuantity(int $itemId, mixed $quantity): void
    {
        $item = SupplierOrderItem::whereHas('order', fn ($q) => $q->where('status', 'draft'))->with('order.supplier')->findOrFail($itemId);

        Validator::make(['quantity' => $quantity], [
            'quantity' => ['required', 'integer', 'min:'.$item->order->supplier->min_order_qty, 'max:100000'],
        ], [], ['quantity' => __('Quantity')])->validate();

        $item->update(['quantity' => (int) $quantity]);
    }

    public function confirmOrdered(int $id): void
    {
        $this->confirm($id, 'order');
    }

    public function confirmDiscard(int $id): void
    {
        $this->confirm($id, 'discard');
    }

    public function markOrdered(int $id, MarkOrderOrdered $markOrderOrdered): void
    {
        $markOrderOrdered->handle($this->draft($id));
        $this->cancel();
    }

    public function discard(int $id): void
    {
        $this->draft($id)->delete();
        $this->cancel();
    }

    public function cancel(): void
    {
        $this->confirmingId = $this->confirmingKind = null;
    }

    private function confirm(int $id, string $kind): void
    {
        $this->confirmingId = $this->draft($id)->id;
        $this->confirmingKind = $kind;
    }

    private function draft(int $id): SupplierOrder
    {
        return SupplierOrder::where('status', 'draft')->findOrFail($id);
    }

    public function render(): View
    {
        $orders = SupplierOrder::where('status', 'draft')->with(['supplier', 'items.productUnit.product.units'])->get()->sortBy('supplier.name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $current = $orders->firstWhere('supplier_id', $this->supplierId) ?? $orders->first();
        // D16: whether the goods arrived is not known (receipts are not linked to orders), so only the latest five.
        $ordered = SupplierOrder::where('status', 'ordered')->with(['supplier', 'items.productUnit.product'])->latest('ordered_at')->latest('id')->limit(5)->get();
        $shop = ShopSetting::current();

        return view('livewire.supplier-orders', [
            'orders' => $orders,
            'current' => $current,
            'ordered' => $ordered,
            // At today's cost: an order keeps quantities, not prices.
            'cost' => $orders->concat($ordered)->mapWithKeys(fn (SupplierOrder $order) => [
                $order->id => $order->items->sum(fn ($item) => $item->quantity * $item->productUnit->factor * $item->productUnit->product->cost_price),
            ]),
            'timeZone' => $shop->time_zone,
            // The shape resources/js/share/orderText.js documents: quantities in purchase units.
            'orderJson' => $current ? json_encode([
                'shop' => $shop->business_name,
                'date' => now($shop->time_zone)->toDateString(),
                'items' => $current->items->map(fn ($item) => [
                    'quantity' => $item->quantity, 'unit' => $item->productUnit->name, 'name' => $item->productUnit->product->name,
                ])->all(),
            ]) : null,
            'confirming' => $this->confirmingId ? $orders->firstWhere('id', $this->confirmingId) : null,
        ])->title(__('Supplier orders'));
    }
}
