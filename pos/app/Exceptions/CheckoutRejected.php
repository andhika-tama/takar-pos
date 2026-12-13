<?php

namespace App\Exceptions;

use App\Support\PricedSale;
use RuntimeException;

/** A refused checkout: nothing was recorded. cart is the server's pricing of the requested lines, when it has one. */
class CheckoutRejected extends RuntimeException
{
    public const STOCK = 'stock';

    public const PRICE_MISMATCH = 'price_mismatch';

    public const PROMO_CHANGED = 'promo_changed'; // the promo in force is not the one the till saw

    public const DISCOUNT_LIMIT = 'discount_limit';

    public const INACTIVE = 'inactive'; // a unit or product is unknown or deactivated

    public const INVALID_DISCOUNT = 'invalid_discount'; // e.g. a nominal discount above its line

    public const PAYMENT = 'payment'; // tunai below the total, or QRIS not confirmed

    public function __construct(public readonly string $reason, string $message, public readonly ?PricedSale $cart = null)
    {
        parent::__construct($message);
    }
}
