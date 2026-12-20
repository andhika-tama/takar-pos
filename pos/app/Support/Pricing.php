<?php

namespace App\Support;

use InvalidArgumentException;

/** resources/js/till/pricing.js mirrors this; tests/fixtures/pricing-cases.json keeps them equal. */
final class Pricing
{
    /**
     * Grosir tier or promo, whichever is lower (a promo replaces a manual discount), then the transaction discount,
     * then tax on the net. unit_price is the sell price; each result line says the unit price it was charged at.
     *
     * @param  list<array{unit_price: int, quantity: int, base_quantity: int, tiers?: list<array{min_qty: int, unit_price: int}>, manual_discount?: array{type: string, value: int}, promo?: array{type: string, value: int}}>  $lines
     * @param  array{type: string, value: int}|null  $txDiscount
     *
     * @throws InvalidArgumentException message "invalid_discount" when a discount is out of range
     */
    public static function price(array $lines, ?array $txDiscount, int $taxBp): PricedSale
    {
        $values = $itemDiscounts = $sources = $unitPrices = [];

        foreach ($lines as $i => $line) {
            $unitPrices[$i] = $line['unit_price'];
            $values[$i] = $line['unit_price'] * $line['quantity'];
            $promo = $line['promo'] ?? null;
            $tierPrice = self::tierPrice($line['tiers'] ?? [], $line['quantity']);
            $promoDiscount = null;

            if ($promo !== null) {
                // A nominal promo is per base unit and never takes the line below Rp0.
                $promoDiscount = $promo['type'] === 'nominal'
                    ? min($promo['value'] * $line['base_quantity'], $values[$i])
                    : self::discount($values[$i], $promo);
            }

            // TIER-2, D22: the lower of the tier total and the promo total, never both; a tie goes to the promo.
            $tierWins = $tierPrice !== null && ($promoDiscount === null || $tierPrice * $line['quantity'] < $values[$i] - $promoDiscount);
            if ($tierWins) {
                $unitPrices[$i] = $tierPrice;
                $values[$i] = $tierPrice * $line['quantity'];
                $promoDiscount = null;
            }

            if ($promoDiscount !== null) {
                $sources[$i] = 'promo';
                $itemDiscounts[$i] = $promoDiscount;
            } else {
                // TIER-4: a manual discount applies after the tier price.
                $sources[$i] = $tierWins ? 'tier' : 'normal';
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
                'unit_price' => $unitPrices[$i],
                'item_discount' => $itemDiscounts[$i],
                'price_source' => $sources[$i],
                'transaction_discount_share' => $shares[$i],
                'net_total' => $nets[$i],
                'tax_share' => $taxShares[$i],
            ], array_keys($lines)),
        );
    }

    /**
     * TIER-1: the price of the highest tier the quantity reaches, or null.
     *
     * @param  list<array{min_qty: int, unit_price: int}>  $tiers
     */
    private static function tierPrice(array $tiers, int $quantity): ?int
    {
        $best = null;
        foreach ($tiers as $tier) {
            if ($tier['min_qty'] <= $quantity && ($best === null || $tier['min_qty'] > $best['min_qty'])) {
                $best = $tier;
            }
        }

        return $best['unit_price'] ?? null;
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
