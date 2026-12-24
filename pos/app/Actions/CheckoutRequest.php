<?php

namespace App\Actions;

/**
 * What the till sends to Checkout. Task 11 validates the HTTP input and builds this. Discounts are
 * {type: percent|nominal, value} (percent in basis points). payment: {method: tunai|qris, paid?, confirmed?, reference?}.
 */
final readonly class CheckoutRequest
{
    /**
     * @param  list<array{product_unit_id: int, quantity: int, manual_discount?: array{type: string, value: int}|null, promo_id?: int|null}>  $lines  promo_id: the promo the till saw (null: none)
     * @param  array{type: string, value: int}|null  $transactionDiscount
     * @param  array{method: string, paid?: int, confirmed?: bool, reference?: string|null}  $payment
     */
    public function __construct(
        public string $checkoutKey,
        public array $lines,
        public ?array $transactionDiscount,
        public array $payment,
        public int $clientTotal,
        public ?int $cashierId = null, // whom the till was selling for, when it says so
    ) {}

    /** @param  array<string, mixed>  $data  snake_case keys, as the till sends them */
    public static function fromArray(array $data): self
    {
        return new self($data['checkout_key'], array_values($data['lines']), $data['transaction_discount'] ?? null, $data['payment'], $data['client_total'], $data['cashier_id'] ?? null);
    }
}
