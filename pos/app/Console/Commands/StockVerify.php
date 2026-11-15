<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('stock:verify')]
#[Description('Check that every product\'s on-hand stock equals its stock ledger sum')]
class StockVerify extends Command
{
    /** STK-1: exits 1 when any product's stock_on_hand differs from SUM(stock_movements.quantity). */
    public function handle(): int
    {
        $mismatches = DB::select('SELECT p.id, p.name, p.stock_on_hand, COALESCE(SUM(m.quantity), 0) AS ledger
            FROM products p LEFT JOIN stock_movements m ON m.product_id = p.id
            GROUP BY p.id HAVING p.stock_on_hand <> COALESCE(SUM(m.quantity), 0) ORDER BY p.id');

        if ($mismatches === []) {
            $this->info(__('On-hand stock matches the ledger for every product.'));

            return self::SUCCESS;
        }

        $this->table([__('ID'), __('Product'), __('On hand'), __('Ledger sum')],
            array_map(fn ($row) => [$row->id, $row->name, $row->stock_on_hand, $row->ledger], $mismatches));
        $this->error(__(':count products do not match the ledger.', ['count' => count($mismatches)]));

        return self::FAILURE;
    }
}
