<?php

namespace App\Support;

use InvalidArgumentException;

/** resources/js/till/pricing.js mirrors this; tests/fixtures/pricing-cases.json keeps them equal. */
final class Pricing
{
    /**
     * Item discounts (a promo replaces a manual one), then the transaction discount, then tax on the net.
     *
     * @param  list<array{unit_price: int, quantity: int, base_quantity: int, manual_discount?: array{type: string, value: int}, promo?: array{type: string, value: int}}>  $lines
     * @param  array{type: string, value: int}|null  $txDiscount
     *
     * @throws InvalidArgumentException message "invalid_discount" when a discount is out of range
     */
    public static function price(array $lines, ?array $txDiscount, int $taxBp): PricedSale
    {
        $values = $itemDiscounts = $sources = [];

        foreach ($lines as $i => $line) {
            $values[$i] = $line['unit_price'] * $line['quantity'];
            $promo = $line['promo'] ?? null;

            if ($promo !== null) {
                $sources[$i] = 'promo';
                // A nominal promo is per base unit and never takes the line below Rp0.
                $itemDiscounts[$i] = $promo['type'] === 'nominal'
                    ? min($promo['value'] * $line['base_quantity'], $values[$i])
                    : self::discount($values[$i], $promo);
            } else {
                $sources[$i] = 'normal';
                $itemDiscounts[$i] = isset($line['manual_discount']) ? self::discount($values[$i], $line['manual_discount']) : 0;
            }
        }

        $afterItems = array_map(fn ($v, $d) => $v - $d, $values, $itemDiscounts);
        $txAmount = $txDiscount === null ? 0 : self::discount(array_sum($afterItems), $txDiscount);
        $shares = self::allocate($txAmount, $afterItems);
        $nets = array_map(fn ($v, $s) => $v - $s, $afterItems, $shares);
        $net = array_sum($nets);
        $tax = Money::percentOf($net, $taxBp);
        $taxShares = self::allocate($tax, $nets);

        return new PricedSale(
            array_sum($values),
            array_sum($itemDiscounts),
            $txAmount,
            $net,
            $tax,
            $net + $tax,
            array_map(fn ($i) => [
                'item_discount' => $itemDiscounts[$i],
                'price_source' => $sources[$i],
                'transaction_discount_share' => $shares[$i],
                'net_total' => $nets[$i],
                'tax_share' => $taxShares[$i],
            ], array_keys($lines)),
        );
    }

    /** @param  array{type: string, value: int}  $discount */
    private static function discount(int $base, array $discount): int
    {
        $value = $discount['value'];

        return match ($discount['type']) {
            'percent' => $value >= 0 && $value <= 10000 ? Money::percentOf($base, $value) : throw new InvalidArgumentException('invalid_discount'),
            'nominal' => $value >= 0 && $value <= $base ? $value : throw new InvalidArgumentException('invalid_discount'),
            default => throw new InvalidArgumentException('invalid_discount'),
        };
    }

    /**
     * Split $total over $weights in proportion. Each share is the rounded cumulative
     * difference, so shares sum exactly to $total, the last takes the remainder, and no
     * share exceeds its weight. Keep in step with allocate() in pricing.js.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    private static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $shares = [];
        $cumulative = 0;
        $given = 0;

        foreach ($weights as $weight) {
            $cumulative += $weight;
            $upTo = $sum === 0 ? 0 : self::roundDiv($total * $cumulative, $sum);
            $shares[] = $upTo - $given;
            $given = $upTo;
        }

        return $shares;
    }

    private static function roundDiv(int $numerator, int $divisor): int
    {
        return intdiv($numerator, $divisor) + (2 * ($numerator % $divisor) >= $divisor ? 1 : 0);
    }
}
