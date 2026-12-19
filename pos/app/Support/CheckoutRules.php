<?php

namespace App\Support;

/** The body rules the online checkout and the offline sync share, so the two routes cannot drift. */
final class CheckoutRules
{
    /** @param  array<string, mixed>  $input  the request body: the discount maxima depend on its discount types */
    public static function for(array $input): array
    {
        $discount = fn (string $key) => [
            $key => ['nullable', 'array:type,value'],
            "$key.type" => ["required_with:$key", 'in:percent,nominal'],
            // A percent discount is in basis points, so at most 10000. A nominal one is capped at Rp1 triliun so int maths cannot overflow (Pricing refuses one above its line).
            "$key.value" => ["required_with:$key", 'integer:strict', 'min:0', 'max:'.(data_get($input, "$key.type") === 'percent' ? 10000 : 1_000_000_000_000)],
        ];

        return [
            'checkout_key' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_unit_id' => ['required', 'integer:strict'],
            'lines.*.quantity' => ['required', 'integer:strict', 'min:1', 'max:100000'],
            'lines.*.promo_id' => ['nullable', 'integer:strict'],
            'payment' => ['required', 'array'],
            'payment.method' => ['required', 'in:tunai,qris'],
            'payment.paid' => ['required_if:payment.method,tunai', 'nullable', 'integer:strict', 'min:0', 'max:1000000000000'],
            'payment.confirmed' => ['nullable', 'boolean:strict'],
            'payment.reference' => ['nullable', 'string', 'max:32'],
            'client_total' => ['required', 'integer:strict', 'min:0', 'max:1000000000000'],
            ...$discount('transaction_discount'),
            ...collect($input['lines'] ?? [])->keys()->flatMap(fn ($i) => $discount("lines.$i.manual_discount"))->all(),
        ];
    }
}
