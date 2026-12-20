<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\ShopSetting;
use Carbon\Carbon;

/** RCPT-1, RCPT-2: the 58 mm receipt as text lines. Mirrors resources/js/till/receipt.js; tests/fixtures/receipt-cases.json keeps them equal. */
final class Receipt
{
    public const WIDTH = 32;

    /** The TOTAL line is printed at 18 px, 16 columns, when it fits. */
    public const TOTAL_WIDTH = 16;

    /** A stored sale as the plain array receiptLines() takes in JavaScript. @return array<string, mixed> */
    public static function saleArray(Sale $sale): array
    {
        return [
            'number' => $sale->number,
            'sold_at' => $sale->sold_at->toIso8601String(),
            'cashier' => $sale->cashier->name,
            'items' => $sale->items->map->only(['product_name', 'unit_name', 'unit_factor', 'quantity', 'unit_price', 'item_discount', 'promo_name'])->all(),
            'transaction_discount_amount' => $sale->transaction_discount_amount,
            'tax_amount' => $sale->tax_amount,
            'grand_total' => $sale->grand_total,
            'payment' => $sale->payment->only(['method', 'amount_tendered', 'change_amount']),
        ];
    }

    /** @return array{business_name: string, address: string, time_zone: string} */
    public static function shopArray(ShopSetting $shop): array
    {
        return ['business_name' => $shop->business_name, 'address' => (string) $shop->address, 'time_zone' => $shop->time_zone];
    }

    /**
     * @param  array<string, mixed>  $sale
     * @param  array<string, mixed>  $shop
     * @return list<string> lines of at most 32 characters
     */
    public static function lines(array $sale, array $shop, bool $unsent = false): array
    {
        $rule = str_repeat('-', self::WIDTH);
        $at = Carbon::parse($sale['sold_at'])->setTimezone($shop['time_zone'])->format('d/m/Y H.i');

        $lines = [
            ...array_map(self::center(...), self::wrap($shop['business_name'])),
            ...array_map(self::center(...), self::wrap($shop['address'] ?? '')),
            $rule,
            ...($sale['number'] ? self::row($at, $sale['number']) : [$at]),
            ...self::wrap(__('Cashier').': '.$sale['cashier']),
            $rule,
        ];

        foreach ($sale['items'] as $item) {
            $unit = $item['unit_factor'] > 1 ? "{$item['unit_name']} ({$item['unit_factor']})" : $item['unit_name'];
            array_push($lines, ...self::wrap($item['product_name']));
            array_push($lines, ...self::row("  {$item['quantity']} $unit x ".angka($item['unit_price']), angka($item['quantity'] * $item['unit_price'])));

            if ($item['item_discount'] > 0) {
                array_push($lines, ...self::row($item['promo_name'] ?? __('Discount'), angka(-$item['item_discount'])));
            }
        }

        $lines[] = $rule;
        if ($sale['transaction_discount_amount'] > 0) {
            array_push($lines, ...self::row(__('Transaction discount'), angka(-$sale['transaction_discount_amount'])));
        }
        if ($sale['tax_amount'] > 0) {
            array_push($lines, ...self::row(__('Tax'), angka($sale['tax_amount'])));
        }

        $label = __('Receipt total');
        $total = rupiah($sale['grand_total']);
        array_push($lines, ...self::row($label, $total, mb_strlen($label) + 2 + mb_strlen($total) <= self::TOTAL_WIDTH ? self::TOTAL_WIDTH : self::WIDTH));

        $payment = $sale['payment'];
        if ($payment['method'] === 'qris') {
            array_push($lines, ...self::row('QRIS', angka($sale['grand_total'])));
        } else {
            array_push($lines, ...self::row(__('Cash'), angka($payment['amount_tendered'])), ...self::row(__('Change given'), angka($payment['change_amount'])));
        }

        array_push($lines, $rule, self::center(__('Thank you')));
        if ($unsent) {
            $lines[] = self::center(__('Not yet sent'));
        }

        return $lines;
    }

    /** The big TOTAL line: the layout decides, so the page and the JS agree. */
    public static function isTotal(string $line): bool
    {
        return mb_strlen($line) <= self::TOTAL_WIDTH && str_starts_with($line, __('Receipt total'));
    }

    private static function center(string $text): string
    {
        return str_repeat(' ', intdiv(self::WIDTH - mb_strlen($text), 2)).$text;
    }

    /** @return list<string> text broken at spaces into lines of at most $width; a longer word is cut */
    private static function wrap(string $text, int $width = self::WIDTH): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if ($line !== '' && mb_strlen($line) + 1 + mb_strlen($word) <= $width) {
                $line .= ' '.$word;

                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            while (mb_strlen($word) > $width) {
                $lines[] = mb_substr($word, 0, $width);
                $word = mb_substr($word, $width);
            }
            $line = $word;
        }

        return $line === '' ? $lines : [...$lines, $line];
    }

    /** @return list<string> left and right on one line; when they do not fit, the right part goes alone on the next */
    private static function row(string $left, string $right, int $width = self::WIDTH): array
    {
        $gap = $width - mb_strlen($left) - mb_strlen($right);
        if ($gap >= 1) {
            return [$left.str_repeat(' ', $gap).$right];
        }

        return [...(mb_strlen($left) <= $width ? [$left] : self::wrap($left, $width)), mb_str_pad($right, $width, ' ', STR_PAD_LEFT)];
    }
}
