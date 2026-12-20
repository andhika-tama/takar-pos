<?php

namespace Tests\Feature;

use App\Actions\AdjustStock;
use App\Livewire\Restock;
use App\Models\Product;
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

        Livewire::actingAs($this->owner)->test(Restock::class)->assertSee('Barang lambat laku')->assertSee('Kecap Lama')->assertSee('Rp10.000');

        $this->actingAs(User::factory()->kasir()->create())->get(route('restock'))->assertForbidden();
    }
}
