<?php

namespace App\Http\Controllers;

use App\Actions\Checkout;
use App\Actions\CheckoutRequest;
use App\Exceptions\CheckoutRejected;
use App\Support\CheckoutRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SELL-9, PAY-1..PAY-3: POST /pos/checkout, the online sale from the till. */
class CheckoutController extends Controller
{
    public function __invoke(Request $request, Checkout $checkout): JsonResponse
    {
        $data = $request->validate([...CheckoutRules::for($request->all()), 'cashier_id' => ['nullable', 'integer:strict']]);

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
}
