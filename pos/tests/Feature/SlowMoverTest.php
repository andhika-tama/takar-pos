<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Actions\CorrectSale;
use App\Livewire\Promos;
use App\Livewire\Restock;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Support\SlowMovers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** MRG-2: active products with stock and no sale in 30 days, biggest stock value first. */
class SlowMoverTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
    }

    private function product(string $name, int $stock, int $cost): Product
    {
        $product = Product::factory()->create(['name' => $name, 'cost_price' => $cost]);
        if ($stock > 0) {
            app(AdjustStock::class)->handle($product, $stock, 'Stok awal', $this->owner);
        }

        return $product;
    }

    public function test_it_lists_unsold_stock_by_value_and_leaves_out_sold_empty_and_inactive_products(): void
    {
        $small = $this->product('Kecil', 10, 1000);      // 10.000
        $big = $this->product('Besar', 5, 10000);        // 50.000
        $sold = $this->product('Laku', 10, 5000);
        $this->product('Kosong', 0, 9000);
        $off = $this->product('Nonaktif', 10, 9000);
        $off->forceFill(['deactivated_at' => now()])->save();
        $this->sell($this->owner, [[$sold->baseUnit(), 1]]);

        $this->assertSame(['Besar', 'Kecil'], SlowMovers::list()->pluck('name')->all());
    }

    public function test_a_sale_older_than_the_window_does_not_count(): void
    {
        $old = $this->product('Lama', 10, 1000);
        $sale = $this->sell($this->owner, [[$old->baseUnit(), 1]]);
        // sales are insert-only, so age the sale with the trigger off for this test
        DB::unprepared('ALTER TABLE sales DISABLE TRIGGER USER');
        DB::table('sales')->where('id', $sale->id)->update(['sold_at' => now()->subDays(31)]);
        DB::unprepared('ALTER TABLE sales ENABLE TRIGGER USER');

        $this->assertSame(['Lama'], SlowMovers::list()->pluck('name')->all());
        $this->assertSame([], SlowMovers::list(60)->pluck('name')->all());
    }

    public function test_the_restock_page_shows_the_list_to_the_owner_only(): void
    {
        $this->product('Kecap Lama', 4, 2500);

        Livewire::actingAs($this->owner)->withQueryParams(['tab' => 'jarang-laku'])->test(Restock::class)
            ->assertSee('1 produk jarang laku')->assertSee('Kecap Lama')->assertSee('Rp10.000')->assertSee('Belum pernah')->assertDontSee('Hitung ulang');
        // The advice tab no longer carries the list.
        Livewire::withQueryParams([])->test(Restock::class)->assertDontSee('Kecap Lama');

        $this->actingAs(User::factory()->kasir()->create())->get(route('restock'))->assertForbidden();
    }

    // D17: last sale and units sold in 8 weeks, net of voids and returns.
    public function test_history_gives_the_last_sale_and_eight_weeks_net_of_voids_and_returns(): void
    {
        $this->travelTo('2026-12-20 10:00:00+07:00');
        $product = $this->product('Sirup', 100, 1000);
        $never = $this->product('Belum', 5, 1000);
        $this->sellOn('2026-10-01', $product, 9);       // older than 8 weeks: only a last-sale candidate
        $this->sellOn('2026-11-01', $product, 5);
        $returned = $this->sellOn('2026-11-10', $product, 4);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items()->sole()->id, 'quantity' => 1]], 'Rusak', $this->owner);
        app(CorrectSale::class)->void($this->sellOn('2026-11-18', $product, 7), 'Salah ketik', $this->owner);
        $all = $this->sellOn('2026-11-19', $product, 2);
        app(CorrectSale::class)->return($all, [['sale_item_id' => $all->items()->sole()->id, 'quantity' => 2]], 'Rusak', $this->owner);

        $history = SlowMovers::history([$product->id, $never->id]);

        $this->assertSame(8, $history[$product->id]['sold']); // 5 + 4 - 1
        $this->assertSame('2026-11-10', $history[$product->id]['last']->setTimezone('Asia/Jakarta')->toDateString());
        $this->assertArrayNotHasKey($never->id, $history);

        Livewire::actingAs($this->owner)->withQueryParams(['tab' => 'jarang-laku'])->test(Restock::class)
            ->assertViewHas('slow', fn ($rows) => $rows->pluck('lastDays', 'name')->all() === ['Sirup' => 40, 'Belum' => null])
            ->assertViewHas('longest', fn (array $row) => $row['name'] === 'Sirup')
            ->assertSee('40 hari lalu')->assertSeeHtml(route('promos', ['product' => $product->id]));
    }

    public function test_buat_promo_opens_the_promo_form_with_that_product_only_when_it_is_a_real_active_one(): void
    {
        $product = $this->product('Sirup', 5, 1000);
        $off = $this->product('Nonaktif', 5, 1000);
        $off->forceFill(['deactivated_at' => now()])->save();
        $open = fn ($value) => Livewire::actingAs($this->owner)->withQueryParams(['product' => $value])->test(Promos::class);

        $open((string) $product->id)->assertSet('showForm', true)->assertSet('product_ids', [$product->id]);
        foreach ([(string) $off->id, '999999', 'x', ['1']] as $bad) {
            $open($bad)->assertSet('showForm', false)->assertSet('product_ids', []);
        }
    }

    private function sellOn(string $date, Product $product, int $quantity): Sale
    {
        $sale = $this->sell($this->owner, [[$product->baseUnit(), $quantity]]);
        // sales are insert-only, so date the sale with the trigger off
        DB::unprepared('ALTER TABLE sales DISABLE TRIGGER USER');
        DB::table('sales')->where('id', $sale->id)->update(['sold_at' => $date.' 12:00:00+07']);
        DB::unprepared('ALTER TABLE sales ENABLE TRIGGER USER');

        return $sale->refresh();
    }
}
