<?php

namespace App\Support;

/** Result of Pricing::price(); toArray() has the same shape as the JS price() result. */
final readonly class PricedSale
{
    /** @param  list<array{unit_price: int, item_discount: int, price_source: string, transaction_discount_share: int, net_total: int, tax_share: int}>  $lines */
    public function __construct(
        public int $grossTotal,
        public int $itemDiscountTotal,
        public int $transactionDiscountAmount,
        public int $netTotal,
        public int $taxAmount,
        public int $grandTotal,
        public array $lines,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'gross_total' => $this->grossTotal,
            'item_discount_total' => $this->itemDiscountTotal,
            'transaction_discount_amount' => $this->transactionDiscountAmount,
            'net_total' => $this->netTotal,
            'tax_amount' => $this->taxAmount,
            'grand_total' => $this->grandTotal,
            'lines' => $this->lines,
        ];
    }
}
