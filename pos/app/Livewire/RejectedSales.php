<?php

namespace App\Livewire;

use App\Http\Controllers\Api\SyncSalesController;
use App\Models\ProductUnit;
use App\Models\RejectedSync;
use App\Models\ShopSetting;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\WithPagination;

/** OFF-9, REV-1: offline sales the server refused, newest first, read-only. The Owner follows up by hand. */
class RejectedSales extends Component
{
    use WithPagination;

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function render(): View
    {
        // A rejection that lost a race to the same sale recorded online is no longer a rejection.
        $rejections = RejectedSync::with('device:id,label')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sales')->whereColumn('sales.checkout_key', 'rejected_syncs.checkout_key'))
            ->latest('received_at')->latest('id')
            ->paginate(20);

        // The payloads are the device's body, so every field is read defensively. Names are looked up once for the page.
        $payloads = $rejections->getCollection()->map(fn (RejectedSync $row) => is_array($row->payload) ? $row->payload : []);
        $unitIds = $payloads->flatMap(fn (array $payload) => collect(is_array($payload['lines'] ?? null) ? $payload['lines'] : [])
            ->map(fn ($line) => is_array($line) ? ($line['product_unit_id'] ?? null) : null))->filter(fn ($id) => is_int($id))->unique();
        $units = ProductUnit::with('product:id,name')->whereIn('id', $unitIds)->get()->keyBy('id');
        $cashiers = User::whereIn('id', $payloads->map(fn (array $payload) => $payload['cashier_id'] ?? null)->filter(fn ($id) => is_int($id)))
            ->pluck('name', 'id');

        $summaries = $rejections->getCollection()->mapWithKeys(function (RejectedSync $row, int $i) use ($payloads, $units, $cashiers) {
            $payload = $payloads[$i];
            $lines = is_array($payload['lines'] ?? null) ? array_filter($payload['lines'], 'is_array') : [];
            $method = $payload['payment']['method'] ?? null;

            return [$row->id => [
                'cashier' => is_int($payload['cashier_id'] ?? null) ? $cashiers[$payload['cashier_id']] ?? null : null,
                'lineCount' => count($lines),
                'items' => collect($lines)->map(fn (array $line) => ($units[$line['product_unit_id'] ?? null] ?? null)
                    ? $units[$line['product_unit_id']]->product->name.' × '.(int) ($line['quantity'] ?? 0).($units[$line['product_unit_id']]->factor > 1 ? ' '.$units[$line['product_unit_id']]->name : '')
                    : null)->filter()->values()->all(),
                'total' => is_int($payload['client_total'] ?? null) ? $payload['client_total'] : null,
                'method' => $method === 'qris' ? __('QRIS') : ($method === 'tunai' ? __('Cash') : null),
            ]];
        });

        return view('livewire.rejected-sales', [
            'rejections' => $rejections,
            'summaries' => $summaries,
            'messages' => SyncSalesController::MESSAGES,
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Rejected sales'));
    }
}
