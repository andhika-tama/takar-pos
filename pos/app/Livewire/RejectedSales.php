<?php

namespace App\Livewire;

use App\Actions\ResolveRejectedSync;
use App\Http\Controllers\Api\SyncSalesController;
use App\Models\ProductUnit;
use App\Models\RejectedSync;
use App\Models\ShopSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\WithPagination;

/** OFF-9, REV-1: offline sales the server refused, newest first. The Owner follows up by hand, then marks each handled. */
class RejectedSales extends Component
{
    use WithPagination;

    /** Show the handled ones instead of those still open. */
    public bool $resolved = false;

    public ?int $confirmingId = null;

    public string $note = '';

    public function boot(): void
    {
        Gate::authorize('owner');
    }

    public function updatedResolved(): void
    {
        $this->resetPage();
    }

    public function confirmResolve(int $id): void
    {
        $this->confirmingId = RejectedSync::findOrFail($id)->id;
    }

    public function resolve(int $id, ResolveRejectedSync $resolveRejectedSync): void
    {
        $this->validate(['note' => ['nullable', 'string', 'max:200']], [], ['note' => __('Note')]);
        $resolveRejectedSync->handle(RejectedSync::findOrFail($id), $this->note, Auth::user());
        $this->cancel();
    }

    public function cancel(): void
    {
        $this->reset('confirmingId', 'note');
        $this->resetValidation();
    }

    public function render(): View
    {
        $rejections = RejectedSync::with(['device:id,label', 'resolution.resolvedBy:id,name'])->standing()
            ->when($this->resolved, fn ($query) => $query->whereHas('resolution'), fn ($query) => $query->whereDoesntHave('resolution'))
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

            // Only a full timestamp: a looser string would parse as a relative date.
            $soldAt = is_string($payload['sold_at'] ?? null) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $payload['sold_at'])
                ? rescue(fn () => CarbonImmutable::parse($payload['sold_at']), null, false) : null;

            return [$row->id => [
                'soldAt' => $soldAt,
                'cashier' => is_int($payload['cashier_id'] ?? null) ? $cashiers[$payload['cashier_id']] ?? null : null,
                'count' => collect($lines)->sum(fn (array $line) => is_int($line['quantity'] ?? null) ? $line['quantity'] : 0),
                'items' => collect($lines)->map(function (array $line) use ($units) {
                    if (! $unit = $units[$line['product_unit_id'] ?? null] ?? null) {
                        return null;
                    }
                    $quantity = (int) ($line['quantity'] ?? 0);
                    $subtotal = is_int($line['unit_price'] ?? null) ? $line['unit_price'] * $quantity : null;

                    return [
                        'name' => $unit->product->name,
                        'quantity' => angka($quantity).' '.$unit->name,
                        'subtotal' => is_int($subtotal) ? $subtotal : null, // a float past the int range is not money
                    ];
                })->filter()->values()->all(),
                'total' => is_int($payload['client_total'] ?? null) ? $payload['client_total'] : null,
                'method' => $method === 'qris' ? __('QRIS') : ($method === 'tunai' ? __('Cash') : null),
            ]];
        });

        return view('livewire.rejected-sales', [
            'rejections' => $rejections,
            'summaries' => $summaries,
            'counts' => [RejectedSync::openCount(), RejectedSync::standing()->whereHas('resolution')->count()],
            'messages' => SyncSalesController::MESSAGES,
            'timeZone' => ShopSetting::current()->time_zone,
        ])->title(__('Rejected sales'));
    }
}
