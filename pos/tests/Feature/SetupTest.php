<?php

namespace Tests\Feature;

use App\Actions\CorrectSale;
use App\Livewire\Dashboard;
use App\Models\Category;
use App\Models\Product;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Setup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** D20, REDESIGN.md 7.3 BerandaKosong: a shop without a single sale gets five setup steps on its home page. */
class SetupTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create(['name' => 'Bu Sari']);
    }

    /** @return array<string, bool> */
    private function done(): array
    {
        return array_map(fn (array $step) => $step['done'], Setup::steps());
    }

    private function threeSteps(): Product
    {
        ShopSetting::current()->update(['business_name' => 'Warung Bu Sari']);
        $category = Category::factory()->create();

        return Product::factory()->for($category)->create();
    }

    public function test_a_new_shop_has_no_step_done(): void
    {
        $this->assertSame(
            ['shop' => false, 'category' => false, 'product' => false, 'kasir' => false, 'sale' => false],
            $this->done(),
        );

        Livewire::actingAs($this->owner)->test(Dashboard::class)
            ->assertSee(__('Welcome to Takar, :name', ['name' => 'Bu Sari']))
            ->assertSee(__('Five steps before the shop is ready to sell. :done of 5 done.', ['done' => 0]))
            ->assertSeeHtml('href="'.route('settings').'" class="tk-btn tk-btn--primary')
            ->assertDontSee(__('Omzet today'));
    }

    public function test_the_first_unfinished_step_is_the_only_one_with_a_button(): void
    {
        $this->threeSteps();

        $this->assertSame(['shop' => true, 'category' => true, 'product' => true, 'kasir' => false, 'sale' => false], $this->done());

        $component = Livewire::actingAs($this->owner)->test(Dashboard::class)
            ->assertSee(__('Five steps before the shop is ready to sell. :done of 5 done.', ['done' => 3]))
            ->assertSeeHtml('href="'.route('staff').'" class="tk-btn tk-btn--primary');
        $this->assertSame(1, substr_count($component->html(), 'tk-btn--primary'));
    }

    public function test_with_only_the_sale_left_the_button_leads_to_the_till(): void
    {
        $this->threeSteps();
        User::factory()->kasir()->create();

        Livewire::actingAs($this->owner)->test(Dashboard::class)
            ->assertSee(__('Five steps before the shop is ready to sell. :done of 5 done.', ['done' => 4]))
            ->assertSeeHtml('href="'.route('pos').'" class="tk-btn tk-btn--primary')
            ->assertSee(__('Start selling'));
    }

    public function test_an_inactive_product_or_kasir_does_not_finish_its_step(): void
    {
        Product::factory()->create(['deactivated_at' => now()]);
        User::factory()->kasir()->create(['active' => false]);

        $this->assertFalse($this->done()['product']);
        $this->assertFalse($this->done()['kasir']);
    }

    public function test_the_home_page_of_a_new_shop_keeps_the_backup_line_and_the_notices(): void
    {
        $this->actingAs($this->owner)->get('/')->assertOk()
            ->assertSee('id="notices"', false)
            ->assertSee(__('No backup yet.'));
    }

    public function test_five_of_five_shows_the_normal_home_page_even_after_void_and_return(): void
    {
        $product = $this->threeSteps();
        $kasir = User::factory()->kasir()->create();
        StockMovement::record($product, 10, 'adjustment', $this->owner, 'Stok awal');
        $unit = $product->baseUnit();
        $voided = $this->sell($kasir, [[$unit, 1]]);
        $returned = $this->sell($kasir, [[$unit, 2]]);
        app(CorrectSale::class)->void($voided, 'Salah input', $this->owner);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 2]], 'Rusak', $this->owner);

        $this->assertNull(Setup::steps());
        Livewire::actingAs($this->owner)->test(Dashboard::class)
            ->assertSee(__('Omzet today'))
            ->assertDontSee(__('Set up the shop'));
    }

    public function test_any_sale_ends_the_setup_page_even_with_a_step_left(): void
    {
        $product = Product::factory()->create();
        StockMovement::record($product, 10, 'adjustment', $this->owner, 'Stok awal');
        $this->sell($this->owner, [[$product->baseUnit(), 1]]);

        $this->assertNull(Setup::steps());
    }
}
