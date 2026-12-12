<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** RCPT-1, RCPT-2, PROMO-6, UNIT-6: the 58 mm receipt page and the line layout shared with the till's JS. */
class ReceiptTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kasir = User::factory()->kasir()->create(['name' => 'Rina']);
        ShopSetting::current()->update(['business_name' => 'Toko Bu Sari', 'address' => 'Jl. Mawar 12, Cimahi', 'time_zone' => 'Asia/Jakarta']);
    }

    public function test_the_php_layout_prints_the_same_lines_as_the_js_layout(): void
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/receipt-cases.json'), true)['cases'];

        foreach ($cases as $case) {
            $this->assertSame($case['lines'], Receipt::lines($case['sale'], $case['shop'], $case['unsent']), $case['name']);
        }
    }

    public function test_the_receipt_shows_every_field_with_the_unit_on_each_line(): void
    {
        $kopi = $this->stocked(20, 3500);
        $minyak = $this->stocked(20, 33000);
        $dus = ProductUnit::factory()->for($minyak)->create(['name' => 'dus', 'factor' => 6, 'sell_price' => 198000]);
        $sale = $this->sell($this->kasir, [[$kopi->baseUnit(), 2], [$dus, 1]]);

        $html = $this->actingAs($this->kasir)->get(route('sales.receipt', $sale))->assertOk()->getContent();

        $this->assertStringContainsString('Toko Bu Sari', $html);
        $this->assertStringContainsString('Jl. Mawar 12, Cimahi', $html);
        $this->assertStringContainsString($sale->sold_at->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H.i'), $html);
        $this->assertStringContainsString($sale->number, $html);
        $this->assertStringContainsString('Kasir: Rina', $html);
        $this->assertStringContainsString($kopi->name, $html);
        $this->assertStringContainsString('2 pcs x 3.500', $html);
        $this->assertStringContainsString('1 dus (6) x 198.000', $html);
        $this->assertStringContainsString('Rp205.000', $html);
        $this->assertMatchesRegularExpression('/Tunai\s+205\.000/', $html);
        $this->assertMatchesRegularExpression('/Kembalian\s+0/', $html);
        $this->assertStringNotContainsString('belum terkirim', $html);
    }

    public function test_promo_item_discount_transaction_discount_tax_and_qris_are_shown(): void
    {
        ShopSetting::current()->update(['tax_enabled' => true, 'tax_rate_bp' => 1100]);
        $product = $this->stocked(20, 10000);
        $unit = $product->baseUnit();
        // Promos arrive with Task 19, and sales are insert-only: write the promo line at creation.
        $sale = Sale::create([
            'checkout_key' => (string) Str::uuid(), 'cashier_id' => $this->kasir->id, 'sold_at' => now(), 'received_at' => now(),
            'gross_total' => 20000, 'item_discount_total' => 3000, 'transaction_discount_type' => 'nominal', 'transaction_discount_value' => 1000,
            'transaction_discount_amount' => 1000, 'net_total' => 16000, 'tax_rate_bp' => 1100, 'tax_amount' => 1760, 'grand_total' => 17760,
        ]);
        $sale->items()->create([
            'product_id' => $product->id, 'product_unit_id' => $unit->id, 'product_name' => $product->name, 'unit_name' => 'pcs', 'unit_factor' => 1,
            'quantity' => 2, 'base_quantity' => 2, 'unit_price' => 10000, 'price_source' => 'promo', 'unit_cost' => 5000,
            'item_discount' => 3000, 'promo_name' => 'Promo Gajian', 'transaction_discount_share' => 1000, 'net_total' => 16000, 'tax_share' => 1760,
        ]);
        $sale->payment()->create(['method' => 'qris', 'amount_tendered' => 17760, 'change_amount' => 0, 'qris_confirmed' => true]);

        $html = $this->actingAs($this->kasir)->get(route('sales.receipt', $sale))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/Promo Gajian\s+-3\.000/', $html);
        $this->assertMatchesRegularExpression('/Diskon transaksi\s+-1\.000/', $html);
        $this->assertMatchesRegularExpression('/Pajak\s+1\.760/', $html);
        $this->assertStringContainsString('Rp17.760', $html);
        $this->assertMatchesRegularExpression('/QRIS\s+17\.760/', $html);
        $this->assertStringNotContainsString('Kembalian', $html);
    }

    public function test_the_page_has_58mm_print_css_and_lines_of_at_most_32_characters(): void
    {
        $product = $this->stocked(5, 3000, ['name' => 'Kopi Susu Botol Dingin Rasa Karamel Original 250 ml']);
        $sale = $this->sell($this->kasir, [[$product->baseUnit(), 1]]);

        $response = $this->actingAs($this->kasir)->get(route('sales.receipt', $sale))->assertOk();

        $response->assertSee('@page { size: 58mm auto; margin: 0; }', false);
        $this->assertTrue(Str::of($response->getContent())->contains('48mm'));
        preg_match('/<pre[^>]*>(.*?)<\/pre>/s', $response->getContent(), $pre);
        foreach (explode("\n", html_entity_decode(strip_tags($pre[1]))) as $line) {
            $this->assertLessThanOrEqual(32, mb_strlen($line), $line);
        }
    }

    public function test_the_unit_name_stays_as_sold_after_the_catalog_changes(): void
    {
        $product = $this->stocked(50, 6000);
        $dus = ProductUnit::factory()->for($product)->create(['name' => 'dus', 'factor' => 24, 'sell_price' => 120000]);
        $sale = $this->sell($this->kasir, [[$dus, 1]]);
        $dus->update(['name' => 'karton', 'factor' => 12, 'sell_price' => 90000]);

        $this->actingAs($this->kasir)->get(route('sales.receipt', $sale))->assertSee('1 dus (24) x 120.000');
    }

    public function test_owner_and_kasir_may_open_a_receipt_and_a_guest_or_inactive_user_may_not(): void
    {
        $sale = $this->sell($this->kasir, [[$this->stocked(5, 3000)->baseUnit(), 1]]);

        $this->get(route('sales.receipt', $sale))->assertRedirect('/login');
        $this->actingAs(User::factory()->kasir()->inactive()->create())->get(route('sales.receipt', $sale))->assertRedirect('/login');
        $this->actingAs(User::factory()->owner()->create())->get(route('sales.receipt', $sale))->assertOk();
        $this->actingAs($this->kasir)->get(route('sales.receipt', $sale))->assertOk();
        $this->actingAs($this->kasir)->get('/sales/999999/receipt')->assertNotFound();
    }

    private function stocked(int $stock, int $price, array $attributes = []): Product
    {
        $product = Product::factory()->create($attributes);
        $product->baseUnit()->update(['sell_price' => $price]);
        StockMovement::record($product, $stock, 'adjustment', User::factory()->owner()->create(), 'Stok awal');

        return $product;
    }
}
