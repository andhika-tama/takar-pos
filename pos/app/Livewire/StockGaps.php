<?php

namespace App\Livewire;

use App\Actions\CloseStockGap;
use App\Models\ShopSetting;
use App\Models\StockGap;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\WithPagination;

/** REV-2: the Owner lists open stock gaps and closes each with the counted stock and a reason. Closed gaps stay below. */
class StockGaps extends Component
{
    use WithPagination;

    /** Counted stock typed per gap id, in base units. */
    public array $counted = [];

    /** The reason typed per gap id. */
    public array $reasons = [];

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function close(int $id, CloseStockGap $closeStockGap): void
    {
        $this->validate([
            "counted.$id" => ['required', 'integer', 'min:0', 'max:1000000'],
            "reasons.$id" => ['required', 'string', 'max:255'],
        ], [], ["counted.$id" => __('Counted stock'), "reasons.$id" => __('Reason')]);

        try {
            $closeStockGap->handle(StockGap::findOrFail($id), (int) $this->counted[$id], $this->reasons[$id], Auth::user());
        } catch (ValidationException $e) {
            // The action names its fields counted and reason; this page has one form per gap.
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $messages, string $field) => [($field === 'reason' ? 'reasons.' : 'counted.').$id => $messages])->all());
        }

        unset($this->counted[$id], $this->reasons[$id]);
    }

    public function render(): View
    {
        $with = ['product:id,name,stock_on_hand', 'product.units' => fn ($query) => $query->where('factor', 1), 'sale:id,checkout_key', 'device:id,label'];

        return view('livewire.stock-gaps', [
            'open' => StockGap::where('status', 'open')->with($with)->oldest('id')->get(),
            'closed' => StockGap::where('status', 'closed')->with([...$with, 'closedBy:id,name'])->latest('closed_at')->latest('id')->paginate(20),
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Stock gaps'));
    }
}
