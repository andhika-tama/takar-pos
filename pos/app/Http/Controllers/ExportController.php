<?php

namespace App\Http\Controllers;

use App\Models\ShopSetting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** RPT-4: Owner-only Excel exports. Money is integer rupiah, stock is in base units, and no customer data exists to export. */
class ExportController extends Controller
{
    /**
     * One row per sale line, for the days the sales list shows: a cleared or unreadable date leaves that end open there
     * (Sales\Index). A link that names no date at all means today (shop zone).
     */
    public function sales(Request $request): StreamedResponse
    {
        $zone = ShopSetting::current()->time_zone;
        $today = now($zone)->toDateString();
        $day = function (string $key) use ($request, $zone, $today) {
            $date = $request->query->has($key) ? $request->query($key) : $today; // a cleared one arrives as null

            // PostgreSQL has no year 0.
            return is_string($date) && $date >= '0001-01-01' && CarbonImmutable::canBeCreatedFromFormat($date, 'Y-m-d')
                ? CarbonImmutable::createFromFormat('!Y-m-d', $date, $zone) : null;
        };
        $cashier = $request->query('cashier');
        $from = $day('from');
        $to = $day('to');

        $corrected = DB::table('sale_correction_items')
            ->selectRaw('sale_item_id, SUM(quantity) AS quantity, SUM(net_amount + tax_amount) AS refund')
            ->groupBy('sale_item_id');
        $lines = DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->join('users as u', 'u.id', '=', 's.cashier_id')
            ->join('payments as p', 'p.sale_id', '=', 's.id')
            ->leftJoinSub($corrected, 'r', 'r.sale_item_id', '=', 'i.id')
            // Day edges are bound with their offset so the DB session zone cannot shift them.
            ->when($from, fn ($query) => $query->where('s.sold_at', '>=', $from->toIso8601String()))
            ->when($to, fn ($query) => $query->where('s.sold_at', '<', $to->addDay()->toIso8601String()))
            ->when(is_string($cashier) && ctype_digit($cashier), fn ($query) => $query->where('s.cashier_id', (int) $cashier))
            ->when(in_array($request->query('method'), ['tunai', 'qris'], true), fn ($query) => $query->where('p.method', $request->query('method')))
            ->selectRaw('s.id AS sale_id, s.sold_at, u.name AS cashier, p.method, i.product_name, i.unit_name, i.unit_factor, i.quantity,
                i.unit_price, i.item_discount, i.transaction_discount_share, i.net_total, i.tax_share, i.unit_cost,
                COALESCE(r.quantity, 0) AS returned, COALESCE(r.refund, 0) AS refund,
                EXISTS (SELECT 1 FROM sale_corrections c WHERE c.sale_id = s.id AND c.type = \'void\') AS voided')
            ->orderBy('s.sold_at')->orderBy('i.id');

        return $this->download('penjualan-'.($from?->toDateString() ?? 'awal').'-'.($to?->toDateString() ?? 'akhir').'.xlsx', function (SimpleExcelWriter $sheet) use ($lines, $zone) {
            // One query: lazy() re-ran this sorted join per 1,000 rows (a demo year took 48 s instead of 14 s).
            // shortcut: pdo_pgsql buffers the whole result in libpq, outside memory_limit; switch to keyset paging if multi-year exports are needed.
            foreach ($lines->cursor() as $row) {
                $at = CarbonImmutable::parse($row->sold_at)->setTimezone($zone);
                $sheet->addRow([
                    __('Number') => 'TRX-'.str_pad((string) $row->sale_id, 6, '0', STR_PAD_LEFT),
                    __('Date') => $at->format('Y-m-d'),
                    __('Time') => $at->format('H:i:s'),
                    __('Cashier') => $row->cashier,
                    __('Payment') => $row->method === 'qris' ? __('QRIS') : __('Cash'),
                    __('Product') => $row->product_name,
                    __('Unit') => $row->unit_name,
                    __('Units per pack') => (int) $row->unit_factor,
                    __('Quantity') => (int) $row->quantity,
                    __('Unit price') => (int) $row->unit_price,
                    __('Item discount') => (int) $row->item_discount,
                    __('Transaction discount share') => (int) $row->transaction_discount_share,
                    __('Net') => (int) $row->net_total,
                    __('Tax') => (int) $row->tax_share,
                    __('Cost per base unit') => (int) $row->unit_cost,
                    __('Status') => $row->voided ? __('Voided') : ($row->returned > 0 ? __('Returned') : ''),
                    __('Returned quantity') => (int) $row->returned,
                    __('Refund') => (int) $row->refund,
                ]);
            }
        });
    }

    /** One row per product. Cost and stock value are Owner-only figures (spec section 2). */
    public function stock(): StreamedResponse
    {
        $products = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->join('product_units as u', fn ($join) => $join->on('u.product_id', '=', 'p.id')->where('u.factor', 1))
            ->select('p.name', 'p.stock_on_hand', 'p.on_order', 'p.low_stock_threshold', 'p.cost_price', 'p.deactivated_at')
            ->selectRaw('c.name AS category, s.name AS supplier, u.name AS unit')
            ->orderBy('p.name')->orderBy('p.id');

        return $this->download('stok-'.now(ShopSetting::current()->time_zone)->toDateString().'.xlsx', function (SimpleExcelWriter $sheet) use ($products) {
            foreach ($products->lazy() as $row) {
                $sheet->addRow([
                    __('Product') => $row->name,
                    __('Category') => $row->category,
                    __('Supplier') => $row->supplier,
                    __('Base unit') => $row->unit,
                    __('Stock') => (int) $row->stock_on_hand,
                    __('On order') => (int) $row->on_order,
                    __('Low-stock threshold') => (int) $row->low_stock_threshold,
                    __('Cost price') => (int) $row->cost_price,
                    __('Stock value') => (int) $row->stock_on_hand * (int) $row->cost_price,
                    __('Active') => $row->deactivated_at === null ? __('Yes') : __('No'),
                ]);
            }
        });
    }

    /** Streams rows to the browser as they are written, so a large range never sits in memory. */
    private function download(string $name, callable $fill): StreamedResponse
    {
        return response()->streamDownload(function () use ($name, $fill) {
            $sheet = SimpleExcelWriter::streamDownload($name, 'xlsx', fn ($writer) => $writer->openToFile('php://output'));
            $fill($sheet);
            $sheet->close();
        }, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
