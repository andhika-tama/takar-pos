<?php

namespace App\Exceptions;

use App\Support\PricedSale;
use RuntimeException;

/**
 * A refused checkout: nothing was recorded. cart is the server's pricing of the requested lines, when it has one;
 * lines holds, per line, what the server priced it with (product_unit_id, unit_price, promo_id) so the till can re-sync.
 */
class CheckoutRejected extends RuntimeException
{
    public const STOCK = 'stock';

    public const PRICE_MISMATCH = 'price_mismatch';

    public const PROMO_CHANGED = 'promo_changed'; // the promo in force is not the one the till saw

    public const DISCOUNT_LIMIT = 'discount_limit';

    public const INACTIVE = 'inactive'; // a unit or product is unknown or deactivated

    public const INVALID_DISCOUNT = 'invalid_discount'; // e.g. a nominal discount above its line

    public const PAYMENT = 'payment'; // tunai below the total, or QRIS not confirmed

    public const CASHIER = 'cashier'; // another user signed in on the device since the till was opened

    /** @param  list<array{product_unit_id: int, unit_price: int, promo_id: int|null}>  $lines */
    public function __construct(public readonly string $reason, string $message, public readonly ?PricedSale $cart = null, public readonly array $lines = [])
    {
        parent::__construct($message);
    }

    /** The cart as the 422 body sends it: each priced line with what the server priced it with. */
    public function cartArray(): ?array
    {
        if (! $this->cart) {
            return null;
        }

        $cart = $this->cart->toArray();
        $cart['lines'] = array_map(fn (array $priced, int $i) => $priced + ($this->lines[$i] ?? []), $cart['lines'], array_keys($cart['lines']));

        return $cart;
    }
}
