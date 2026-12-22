<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\ShopSetting;
use App\Support\Receipt;
use Illuminate\Contracts\View\View;

/** RCPT-1, RCPT-2: the 58 mm receipt page, for printing and reprinting a synced sale. */
class ReceiptController extends Controller
{
    public function show(Sale $sale): View
    {
        $sale->load('items', 'payment', 'cashier');

        return view('receipt', ['number' => $sale->number, 'lines' => Receipt::lines(Receipt::saleArray($sale), Receipt::shopArray(ShopSetting::current()))]);
    }
}
