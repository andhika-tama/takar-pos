<?php

namespace Tests\Feature;

use App\Models\PriceChange;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** RCPT-4, PRIV-1: a WhatsApp number typed for a receipt is stored nowhere, whichever route the sale takes. */
class ReceiptPrivacyTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private const NUMBER = '081234567890';

    public function test_no_table_has_a_column_for_a_customer_number(): void
    {
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getColumnListing($table['name']) as $column) {
                if (in_array("{$table['name']}.$column", ['shop_settings.owner_whatsapp', 'suppliers.whatsapp'], true)) {
                    continue; // the Owner's and suppliers' numbers, not a customer's
                }
                $this->assertDoesNotMatchRegularExpression('/whatsapp|phone|telepon|hp$|customer|pelanggan|wa_/i', $column, "{$table['name']}.$column");
            }
        }
    }

    public function test_checkout_and_sync_with_an_extra_number_field_store_it_nowhere(): void
    {
        $kasir = User::factory()->kasir()->create();
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => 3000]);
        PriceChange::where('product_unit_id', $product->baseUnit()->id)->update(['effective_at' => now()->subDays(2)]);
        StockMovement::record($product, 10, 'adjustment', User::factory()->owner()->create(), 'Stok awal');
        $unit = $product->baseUnit();
        $extra = ['whatsapp' => self::NUMBER, 'customer_phone' => '+6281234567890', 'payment' => ['method' => 'tunai', 'paid' => 6000, 'whatsapp' => self::NUMBER]];

        $body = fn () => $extra + [
            'checkout_key' => (string) Str::uuid(),
            'device_id' => (string) Str::uuid(),
            'sold_at' => now()->toIso8601String(),
            'cashier_id' => $kasir->id,
            'lines' => [['product_unit_id' => $unit->id, 'quantity' => 2, 'unit_price' => 3000, 'promo_id' => null, 'manual_discount' => null]],
            'transaction_discount' => null,
            'client_total' => 6000,
        ];

        $this->actingAs($kasir)->postJson('/pos/checkout', $body())->assertSuccessful();
        // The sync route refuses unknown fields (422): whether it keeps the refused body is what the scan below proves.
        $this->actingAs($kasir)->postJson('/api/sync/sales', $body())->assertStatus(422);
        $this->assertSame(1, Sale::count());

        foreach (Schema::getTables() as $table) {
            $rows = json_encode(DB::table($table['name'])->get());
            $this->assertStringNotContainsString(substr(self::NUMBER, 1), $rows, $table['name']);
        }
    }

    public function test_the_till_number_field_is_never_submitted(): void
    {
        $html = $this->actingAs(User::factory()->kasir()->create())->get('/pos')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*id="share-number"[^>]*type="tel"|<input[^>]*type="tel"[^>]*id="share-number"/', $html);
        preg_match('/<input[^>]*id="share-number"[^>]*>/', $html, $input);
        $this->assertStringNotContainsString(' name=', $input[0]);
        $this->assertStringNotContainsString('x-model', $input[0]);
    }
}
