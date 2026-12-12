<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Livewire\Sales\Index;
use App\Livewire\Sales\Show;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** SELL-7, REV-1, COR-1..COR-3: the Owner's sales list and sale detail, with the void and return forms. */
class SalesListTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create(['name' => 'Budi Kasir']);
        $this->product = Product::factory()->create(['name' => 'Gula Pasir']);
        $this->product->baseUnit()->update(['sell_price' => 1000]);
        StockMovement::record($this->product, 20, 'adjustment', $this->owner, 'Stok awal');
    }

    private function sale(?User $cashier = null, int $quantity = 3): Sale
    {
        return $this->sell($cashier ?? $this->kasir, [[$this->product->baseUnit()->refresh(), $quantity]]);
    }

    public function test_only_the_owner_reaches_the_list_and_the_detail(): void
    {
        $sale = $this->sale();

        $this->actingAs($this->kasir)->get('/sales')->assertForbidden();
        $this->get("/sales/{$sale->id}")->assertForbidden();
        $this->get("/sales/{$sale->id}/receipt")->assertOk();

        $this->actingAs($this->owner)->get('/sales')->assertOk()->assertSee($sale->number);
        $this->get("/sales/{$sale->id}")->assertOk()->assertSee($sale->number);
    }

    public function test_livewire_actions_refuse_a_kasir(): void
    {
        $sale = $this->sale();
        $owner = Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale]);

        Livewire::actingAs($this->kasir)->test(Show::class, ['sale' => $sale])->assertForbidden();
        foreach (['confirmVoid', 'cancel', 'void', 'returnItems'] as $action) {
            $component = Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale]);
            $this->actingAs($this->kasir);
            $component->call($action)->assertForbidden();
        }
        $this->assertSame(0, $sale->corrections()->count());
        $owner->assertOk();
    }

    public function test_list_shows_newest_first_with_status_and_an_empty_device_column(): void
    {
        $old = $this->sale();
        $voided = $this->sale();
        $returned = $this->sale();
        app(CorrectSale::class)->void($voided, 'Salah input', $this->owner);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        Livewire::actingAs($this->owner)->test(Index::class)
            ->assertSeeInOrder([$returned->number, $voided->number, $old->number])
            ->assertSee('Budi Kasir')
            ->assertSee('Perangkat')
            ->assertSee('Dibatalkan')
            ->assertSee('Ada retur')
            ->assertSee(rupiah(3000));
    }

    public function test_list_filters_by_cashier_and_date(): void
    {
        $other = User::factory()->kasir()->create(['name' => 'Sinta Kasir']);
        $budi = $this->sale();
        $sinta = $this->sale($other);
        $lastWeek = $this->sale();
        DB::statement('ALTER TABLE sales DISABLE TRIGGER USER');
        DB::table('sales')->where('id', $lastWeek->id)->update(['sold_at' => now()->subDays(10)]);
        DB::statement('ALTER TABLE sales ENABLE TRIGGER USER');

        $list = Livewire::actingAs($this->owner)->test(Index::class)
            ->assertSee($budi->number)->assertSee($sinta->number)->assertDontSee($lastWeek->number);

        $list->set('cashier', $other->id)->assertSee($sinta->number)->assertDontSee($budi->number);
        $list->set('cashier', '')->set('from', now('Asia/Jakarta')->subDays(11)->toDateString())
            ->assertSee($lastWeek->number)->assertSee($budi->number);
        $list->set('to', now('Asia/Jakarta')->subDays(5)->toDateString())
            ->assertSee($lastWeek->number)->assertDontSee($budi->number);
    }

    public function test_detail_shows_the_sale_and_its_corrections(): void
    {
        $sale = $this->sale();
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1]], 'Kemasan rusak', $this->owner);

        Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])
            ->assertSee($sale->number)->assertSee('Budi Kasir')->assertSee('Gula Pasir')
            ->assertSee(rupiah(3000))->assertSee('Tunai')
            ->assertSee('Kemasan rusak')->assertSee('Retur')->assertSee(rupiah(1000))
            ->assertSee(route('sales.receipt', $sale), false)
            ->assertDontSee('confirmVoid'); // a sale with a return cannot be voided (COR-2)
    }

    public function test_void_asks_for_a_reason_then_confirms_and_restores_stock(): void
    {
        $sale = $this->sale();
        $this->assertSame(17, $this->product->refresh()->stock_on_hand);

        $show = Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])
            ->call('confirmVoid')->assertHasErrors(['reason'])->assertSet('confirmingVoid', false)
            ->set('reason', 'Salah input')->call('confirmVoid')->assertSet('confirmingVoid', true)
            ->call('void')->assertHasNoErrors()->assertSet('confirmingVoid', false)
            ->assertSee('Dibatalkan')->assertDontSee('wire:click="confirmVoid"', false);

        $correction = $sale->corrections()->sole();
        $this->assertSame('void', $correction->type);
        $this->assertSame($this->owner->id, $correction->owner_id);
        $this->assertSame(20, $this->product->refresh()->stock_on_hand);
        $show->assertSee('Salah input');
    }

    public function test_return_takes_quantities_per_line_and_restores_stock(): void
    {
        $sale = $this->sale();
        $line = $sale->items->first();

        $show = Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])
            ->call('returnItems')->assertHasErrors(['reason'])
            ->set('reason', 'Rusak')->call('returnItems')->assertHasErrors(['items']) // all quantities are zero
            ->set("quantities.{$line->id}", '4')->call('returnItems')->assertHasErrors(['items']) // more than sold
            ->set("quantities.{$line->id}", '2')->call('returnItems')->assertHasNoErrors();

        $correction = $sale->corrections()->sole();
        $this->assertSame('return', $correction->type);
        $this->assertSame(2000, $correction->refund_total);
        $this->assertSame(19, $this->product->refresh()->stock_on_hand);
        $show->assertSet('reason', '')->assertSet("quantities.{$line->id}", '');

        // Only one left to return now.
        $show->set("quantities.{$line->id}", '2')->set('reason', 'Lagi')->call('returnItems')->assertHasErrors(['items']);
        $this->assertSame(1, $sale->corrections()->count());
    }

    public function test_a_voided_sale_cannot_be_corrected_again_and_the_message_shows(): void
    {
        $sale = $this->sale();
        $line = $sale->items->first();
        app(CorrectSale::class)->void($sale, 'Salah input', $this->owner);

        Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])
            ->set('reason', 'Lagi')->set("quantities.{$line->id}", '1')->call('returnItems')
            ->assertHasErrors(['sale']);
        $this->assertSame(1, $sale->corrections()->count());
    }
}
