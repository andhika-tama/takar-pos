<?php

namespace App\Livewire\Concerns;

use App\Models\ProductUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * CAT-6: the search field and scans on the Owner's product and stock screens (x-product-search in the view, with
 * resources/js/productPicker.js). A scan calls scanned($code) on the component, which uses scannedUnit().
 */
trait PicksProducts
{
    /** Untyped, so a non-string from the client reaches validation instead of a TypeError. */
    public $search = '';

    /** At most this many products in a product choice; the search finds the rest. */
    private const PRODUCT_OPTIONS = 50;

    public function updatedSearch(): void
    {
        $this->resetErrorBag('search');
        try {
            $this->validateOnly('search', ['search' => ['nullable', 'string', 'max:64']]);
        } catch (ValidationException $e) {
            $this->search = '';

            throw $e;
        }
    }

    /**
     * Puts the code in the search field and returns the unit it belongs to: any product, active or not. An unknown
     * code returns null and says so under the search field.
     */
    protected function scannedUnit(string $code): ?ProductUnit
    {
        $this->search = $code;
        $this->updatedSearch();

        $unit = ProductUnit::with('product')->where('barcode', $code)->first();
        if (! $unit) {
            $this->addError('search', __('Barcode :code is not registered', ['code' => $code]));
        }

        return $unit;
    }

    /** $query's products matching the search, capped, plus the chosen ones, so a chosen option never disappears. */
    protected function productOptions(Builder $query, array $chosenIds): Builder
    {
        $matches = (clone $query)->search((string) $this->search)->orderBy('name')->orderBy('id')->limit(self::PRODUCT_OPTIONS)->select('id');

        return $query->where(fn (Builder $q) => $q->whereIn('id', $matches)->orWhereIn('id', array_map('intval', array_filter($chosenIds, 'is_numeric'))))
            ->orderBy('name');
    }
}
