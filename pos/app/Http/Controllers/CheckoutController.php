<?php

namespace App\Http\Controllers;

use App\Actions\Checkout;
use App\Actions\CheckoutRequest;
use App\Exceptions\CheckoutRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SELL-9, PAY-1..PAY-3: POST /pos/checkout, the online sale from the till. */
class CheckoutController extends Controller
{
    public function __invoke(Request $request, Checkout $checkout): JsonResponse
    {
        $discount = fn (string $key) => [
            $key => ['nullable', 'array:type,value'],
            "$key.type" => ["required_with:$key", 'in:percent,nominal'],
            "$key.value" => ["required_with:$key", 'integer:strict', 'min:0', "max:{$this->maxFor($request, $key)}"],
        ];

        $data = $request->validate([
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
            ...collect($request->input('lines', []))->keys()->flatMap(fn ($i) => $discount("lines.$i.manual_discount"))->all(),
        ]);

        try {
            $sale = $checkout->handle(CheckoutRequest::fromArray($data), $request->user());
        } catch (CheckoutRejected $e) {
            return response()->json(['reason' => $e->reason, 'message' => $e->getMessage(), 'cart' => $e->cartArray()], 422);
        }

        return response()->json([
            'sale_id' => $sale->id,
            'number' => $sale->number,
            'receipt_url' => route('sales.receipt', $sale),
        ], $sale->wasRecentlyCreated ? 201 : 200);
    }

    /** A percent discount is in basis points, so at most 10000. A nominal one is capped at Rp1 triliun so int maths cannot overflow (Pricing refuses one above its line). */
    private function maxFor(Request $request, string $key): int
    {
        return $request->input("$key.type") === 'percent' ? 10000 : 1_000_000_000_000;
    }
}
