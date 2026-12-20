<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Livewire\Dashboard;
use App\Livewire\DayClosing;
use App\Livewire\Products;
use App\Livewire\Promos;
use App\Livewire\Restock;
use App\Livewire\Sales\Index;
use App\Livewire\Sales\Show;
use App\Livewire\Settings;
use App\Models\Product;
use App\Models\Promo;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Concerns\SellsProducts;
use Tests\Feature\Fixtures\TypedProps;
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

    public function test_null_for_a_typed_property_keeps_the_page_working(): void
    {
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => 500]);
        StockMovement::record($product, 10, 'adjustment', $this->owner, 'Stok awal');
        $sale = $this->sell($this->owner, [[$product->baseUnit()->refresh(), 1]]);

        foreach ([
            [Index::class, [], 'from', ''],
            [Show::class, ['sale' => $sale], 'reason', ''],
            [Show::class, ['sale' => $sale], 'quantities', []],
            [DayClosing::class, [], 'note', ''],
            [Settings::class, [], 'business_name', ''],
            [Promos::class, [], 'name', ''],
        ] as [$component, $params, $prop, $empty]) {
            Livewire::actingAs($this->owner)->test($component, $params)
                ->set($prop, null)->call('$refresh')->assertOk()->assertSet($prop, $empty);
        }
    }

    /** A fresh process is a fresh boot, as in every PHP-FPM request: the hook must attach before Livewire boots its hook registry. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_null_on_a_fresh_boot_keeps_the_page_working(): void
    {
        Livewire::actingAs($this->owner)->test(Index::class)->set('from', null)->call('$refresh')->assertOk()->assertSet('from', '');
    }

    public function test_nullable_and_untyped_properties_still_take_null(): void
    {
        Livewire::actingAs($this->owner)->test(Restock::class)->set('queuedAt', '2026-12-20')->set('queuedAt', null)->assertSet('queuedAt', null);
        Livewire::actingAs($this->owner)->test(Products::class)->set('search', null)->assertSet('search', null);
    }

    public function test_products_unit_sell_price_holds_no_array(): void
    {
        Livewire::actingAs($this->owner)->test(Products::class)->call('create')->set('units.0.sell_price', ['x'])->assertOk();
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function typedKinds(): array
    {
        return ['int' => ['count', 7], 'float' => ['ratio', 1.5], 'bool' => ['flag', false], 'string' => ['text', ''], 'array' => ['list', []], 'enum' => ['role', Role::Owner]];
    }

    #[DataProvider('typedKinds')]
    public function test_null_restores_every_typed_property_kind(string $prop, mixed $expected): void
    {
        Livewire::test(TypedProps::class)->set($prop, null)->call('$refresh')->assertOk()->assertSet($prop, $expected);
    }

    public function test_empty_string_restores_an_int_property(): void
    {
        Livewire::test(TypedProps::class)->set('count', '')->call('$refresh')->assertOk()->assertSet('count', 7);
    }
}
