<?php

namespace Tests\Feature;

use App\Livewire\Dashboard;
use App\Livewire\Products;
use App\Livewire\Promos;
use App\Livewire\Sales\Show;
use App\Models\Product;
use App\Models\Promo;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** Crafted Livewire input ends in a validation error or a no-op, never a 500. */
class InputHardeningTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
    }

    public function test_dashboard_ignores_an_array_grain(): void
    {
        $this->actingAs($this->owner)->get('/?grain[]=x')->assertOk();
        Livewire::withQueryParams(['grain' => ['x']])->actingAs($this->owner)->test(Dashboard::class)->assertOk()->assertViewHas('grain', 'day');
    }

    public function test_products_unit_fields_hold_no_arrays(): void
    {
        $form = Livewire::actingAs($this->owner)->test(Products::class)->call('create');
        $form->set('units.0.name', ['x'])->assertOk();
        $form->set('units.1.factor', ['x'])->call('removeUnit', 1)->assertOk();
    }

    public function test_products_save_rejects_malformed_unit_rows(): void
    {
        $form = Livewire::actingAs($this->owner)->test(Products::class)->call('create')->set('name', 'Teh');

        foreach ([
            [['name' => 'pcs', 'factor' => 1, 'sell_price' => 1000, 'barcode' => ['x']]],
            [['name' => 'pcs']],
            [5],
        ] as $units) {
            $form->set('units', $units)->call('save')->assertHasErrors();
        }

        $this->assertSame(0, Product::count());
    }

    public function test_promo_rejects_array_discount_and_unknown_ids(): void
    {
        $fields = ['name' => 'Promo', 'starts_at' => '2026-12-20T08:00', 'ends_at' => '2026-12-27T21:00'];
        $form = Livewire::actingAs($this->owner)->test(Promos::class)->call('create');
        foreach ($fields as $field => $value) {
            $form->set($field, $value);
        }

        $form->set('discount_type', 'percent')->set('discount_value', ['1'])->call('save')->assertHasErrors('discount_value');
        $form->set('discount_value', '10')->set('product_ids', [999999])->call('save')->assertHasErrors('product_ids.0');
        $this->assertSame(0, Promo::count());
    }

    public function test_perform_return_requires_the_confirm_sheet(): void
    {
        $owner = $this->owner;
        $kasir = User::factory()->kasir()->create();
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => 500]);
        StockMovement::record($product, 10, 'adjustment', $owner, 'Stok awal');
        $sale = $this->sell($kasir, [[$product->baseUnit()->refresh(), 3]]);
        $lineId = $sale->items()->value('id');

        $form = Livewire::actingAs($owner)->test(Show::class, ['sale' => $sale])
            ->set('reason', 'Rusak')->set("quantities.$lineId", '1')
            ->call('performReturn');
        $this->assertSame(0, $sale->corrections()->count());

        $form->call('returnItems')->call('performReturn');
        $this->assertSame(1, $sale->corrections()->count());
    }
}
