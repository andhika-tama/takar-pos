<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\SimpleExcel\SimpleExcelReader;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** RPT-4, PRIV-1: Excel exports of sales (one row per line) and stock, Owner only, with no customer data. */
class ExportTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create(['name' => 'Sari']);
    }

    private function rows(string $url): array
    {
        $response = $this->actingAs($this->owner)->get($url);
        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', $response->headers->get('Content-Type'));

        $base = tempnam(sys_get_temp_dir(), 'xlsx');
        $path = $base.'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $reader = SimpleExcelReader::create($path);
        $rows = $reader->getRows()->all();
        $this->headers = $reader->getHeaders();
        $reader->close();
        unset($reader);
        gc_collect_cycles();
        unlink($path);
        unlink($base);

        return $rows;
    }

    private array $headers = [];

    private function product(string $name, int $price, int $cost = 400): Product
    {
        $product = Product::factory()->create(['name' => $name, 'cost_price' => $cost]);
        $product->baseUnit()->update(['sell_price' => $price]);
        StockMovement::record($product, 50, 'adjustment', $this->owner, 'Stok awal');

        return $product;
    }

    public function test_sales_export_has_one_row_per_line_with_exact_columns_and_corrections(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 09:30:15', 'Asia/Jakarta'));
        $a = $this->product('Teh Botol', 1000);
        $b = $this->product('Gula', 2000);
        $dus = ProductUnit::factory()->for($b)->create(['name' => 'dus', 'factor' => 10, 'sell_price' => 18000]);

        $kept = $this->sell($this->kasir, [[$a->baseUnit()->refresh(), 3, ['type' => 'nominal', 'value' => 500]], [$dus, 1]]);
        app(CorrectSale::class)->return($kept, [['sale_item_id' => $kept->items()->orderBy('id')->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);
        $voided = $this->sell($this->kasir, [[$a->baseUnit()->refresh(), 2]]);
        app(CorrectSale::class)->void($voided, 'Salah', $this->owner);
        $this->travelTo(CarbonImmutable::parse('2026-11-12 09:00', 'Asia/Jakarta'));
        $this->sell($this->kasir, [[$a->baseUnit()->refresh(), 1]]); // outside the range

        $rows = $this->rows('/exports/sales?from=2026-11-10&to=2026-11-10');

        $this->assertSame([
            'Nomor', 'Tanggal', 'Jam', 'Kasir', 'Pembayaran', 'Produk', 'Satuan', 'Isi', 'Jumlah', 'Harga satuan',
            'Diskon barang', 'Bagian diskon transaksi', 'Neto', 'Pajak', 'Modal per pcs', 'Status',
            'Jumlah diretur', 'Pengembalian',
        ], $this->headers);
        $this->assertCount(3, $rows);

        // Net 3 x 1000 - 500 = 2500; one piece returned refunds 833 (half-up of 2500 / 3).
        $this->assertSame([
            'Nomor' => $kept->number, 'Tanggal' => '2026-11-10', 'Jam' => '09:30:15', 'Kasir' => 'Sari', 'Pembayaran' => 'Tunai',
            'Produk' => 'Teh Botol', 'Satuan' => 'pcs', 'Isi' => 1, 'Jumlah' => 3, 'Harga satuan' => 1000,
            'Diskon barang' => 500, 'Bagian diskon transaksi' => 0, 'Neto' => 2500, 'Pajak' => 0, 'Modal per pcs' => 400,
            'Status' => 'Diretur', 'Jumlah diretur' => 1, 'Pengembalian' => 833,
        ], $rows[0]);
        $this->assertSame(['dus', 10, 1, 18000, 18000, 0, '', 0], [$rows[1]['Satuan'], $rows[1]['Isi'], $rows[1]['Jumlah'], $rows[1]['Harga satuan'], $rows[1]['Neto'], $rows[1]['Jumlah diretur'], $rows[1]['Status'], $rows[1]['Pengembalian']]);
        $this->assertSame([$voided->number, 'Dibatalkan', 2, 2000], [$rows[2]['Nomor'], $rows[2]['Status'], $rows[2]['Jumlah diretur'], $rows[2]['Pengembalian']]);
    }

    public function test_sales_export_filters_by_payment_and_ignores_other_values(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Asia/Jakarta'));
        $p = $this->product('Teh', 1000);
        $cash = $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 1]]);
        $qris = $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 2]], ['payment' => ['method' => 'qris', 'confirmed' => true]]);
        app(CorrectSale::class)->void($cash, 'Salah', $this->owner);
        app(CorrectSale::class)->return($qris, [['sale_item_id' => $qris->items()->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);
        $url = '/exports/sales?from=2026-11-10&to=2026-11-10';

        $this->assertSame([$qris->number], array_column($this->rows($url.'&method=qris'), 'Nomor'));
        $this->assertSame([$cash->number], array_column($this->rows($url.'&method=tunai'), 'Nomor'));
        $this->assertCount(2, $this->rows($url.'&method=transfer'));
        $this->assertCount(2, $this->rows($url.'&method[]=qris'));
    }

    public function test_sales_range_edges_use_the_shop_zone_and_the_cashier_filter(): void
    {
        $p = $this->product('Teh', 1000);
        $other = User::factory()->kasir()->create();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 00:05', 'Asia/Jakarta')); // 17:05 the day before in UTC
        $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 1]]);
        $this->sell($other, [[$p->baseUnit()->refresh(), 1]]);
        $this->travelTo(CarbonImmutable::parse('2026-11-09 23:55', 'Asia/Jakarta'));
        $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 1]]);

        $this->assertCount(2, $this->rows('/exports/sales?from=2026-11-10&to=2026-11-10'));
        $this->assertCount(1, $this->rows('/exports/sales?from=2026-11-10&to=2026-11-10&cashier='.$other->id));
    }

    public function test_sales_at_23_30_and_00_30_land_on_their_own_shop_days(): void
    {
        $p = $this->product('Teh', 1000);
        $this->travelTo(CarbonImmutable::parse('2026-11-10 23:30', 'Asia/Jakarta'));
        $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 1]]);
        $this->travelTo(CarbonImmutable::parse('2026-11-11 00:30', 'Asia/Jakarta'));
        $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 2]]);

        $this->assertSame([1], array_column($this->rows('/exports/sales?from=2026-11-10&to=2026-11-10'), 'Jumlah'));
        $this->assertSame([2], array_column($this->rows('/exports/sales?from=2026-11-11&to=2026-11-11'), 'Jumlah'));
    }

    public function test_the_shop_zone_wins_over_the_app_zone_for_the_range(): void
    {
        ShopSetting::current()->update(['time_zone' => 'Asia/Makassar']); // UTC+8; APP_TIMEZONE stays Asia/Jakarta
        $p = $this->product('Teh', 1000);
        $this->travelTo(CarbonImmutable::parse('2026-11-10 23:30', 'Asia/Makassar')); // 22.30 WIB
        $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 1]]);
        $this->travelTo(CarbonImmutable::parse('2026-11-11 00:30', 'Asia/Makassar')); // 23.30 WIB on the 10th
        $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 2]]);

        $this->assertSame([1], array_column($this->rows('/exports/sales?from=2026-11-10&to=2026-11-10'), 'Jumlah'));
        $this->assertSame([2], array_column($this->rows('/exports/sales?from=2026-11-11&to=2026-11-11'), 'Jumlah'));
    }

    /** The file holds what the sales list shows: there a cleared or unreadable date leaves that end open. */
    public function test_a_cleared_or_unreadable_date_is_an_open_end_and_a_missing_one_means_today(): void
    {
        $p = $this->product('Teh', 1000);
        foreach (['2026-11-08' => 1, '2026-11-09' => 2] as $date => $quantity) {
            $this->travelTo(CarbonImmutable::parse("$date 10:00", 'Asia/Jakarta'));
            $this->sell($this->kasir, [[$p->baseUnit()->refresh(), $quantity]]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Asia/Jakarta'));
        $this->sell($this->kasir, [[$p->baseUnit()->refresh(), 3]]);
        $quantities = fn (string $query) => array_column($this->rows('/exports/sales'.$query), 'Jumlah');

        $this->assertSame([1, 2], $quantities('?from=&to=2026-11-09'));
        $this->assertSame([2, 3], $quantities('?from=2026-11-09&to='));
        $this->assertSame([1, 2, 3], $quantities('?from=&to='));
        $this->assertSame([1, 2, 3], $quantities('?from=nonsense&to=2026-13-45'));
        $this->assertSame([3], $quantities('')); // Beranda's link names no date
    }

    public function test_a_date_postgresql_does_not_know_or_a_list_of_cashiers_does_not_break_the_file(): void
    {
        $this->sell($this->kasir, [[$this->product('Teh', 1000)->baseUnit()->refresh(), 1]]);

        // Year 0 leaves the end open; the oldest and the latest dates are real ones.
        foreach (['from=0000-01-01&to=', 'from=0001-01-01&to=9999-12-31', 'from=&to=&cashier[]=1'] as $query) {
            $this->assertCount(1, $this->rows('/exports/sales?'.$query), $query);
        }
        $this->assertCount(0, $this->rows('/exports/sales?from=&to=0001-01-01'));
    }

    public function test_stock_export_has_one_row_per_product(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-13 10:00', 'Asia/Jakarta'));
        $product = $this->product('Gula', 2000, 1500);
        $product->update(['category_id' => Category::factory()->create(['name' => 'Sembako'])->id, 'supplier_id' => Supplier::factory()->create(['name' => 'PT Maju'])->id, 'low_stock_threshold' => 8]);
        $product->forceFill(['on_order' => 12])->save();

        $response = $this->actingAs($this->owner)->get('/exports/stock');
        $this->assertStringContainsString('stok-2026-11-13.xlsx', $response->headers->get('Content-Disposition'));

        $rows = $this->rows('/exports/stock');

        $this->assertSame([
            'Produk', 'Kategori', 'Supplier', 'Satuan dasar', 'Stok', 'Dipesan', 'Batas stok menipis', 'Harga modal', 'Nilai stok', 'Aktif',
        ], $this->headers);
        $this->assertSame([
            'Produk' => 'Gula', 'Kategori' => 'Sembako', 'Supplier' => 'PT Maju', 'Satuan dasar' => 'pcs', 'Stok' => 50, 'Dipesan' => 12,
            'Batas stok menipis' => 8, 'Harga modal' => 1500, 'Nilai stok' => 75000, 'Aktif' => 'Ya',
        ], $rows[0]);
    }

    public function test_only_the_owner_may_export(): void
    {
        foreach (['/exports/sales', '/exports/stock'] as $url) {
            $this->actingAs($this->kasir)->get($url)->assertForbidden();
        }
        auth()->logout();
        $this->get('/exports/stock')->assertRedirect('/login');
    }
}
