<?php

namespace Tests\Feature;

use App\Actions\SyncOfflineSale;
use App\Actions\SyncResult;
use App\Exceptions\CheckoutRejected;
use App\Livewire\Products;
use App\Models\Device;
use App\Models\DiscountLimitChange;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\PriceHistory;
use App\Support\TillCatalog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** TIER-1..TIER-4, plan D21, D22: grosir quantity prices, kept in price history and checked online and at sync. */
class GrosirTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private const TIERS = [['min_qty' => 6, 'unit_price' => 3200], ['min_qty' => 12, 'unit_price' => 3000]];

    private User $owner;

    private User $kasir;

    private ProductUnit $pcs;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create();
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => 3500, 'tiers' => self::TIERS]);
        // Priced since two days ago, so an offline sale with an earlier device time finds its price.
        PriceChange::where('product_unit_id', $product->baseUnit()->id)->update(['effective_at' => now()->subDays(2)]);
        StockMovement::record($product, 100, 'adjustment', $this->owner, 'Stok awal');
        $this->pcs = $product->baseUnit();
        $this->device = Device::touchFor((string) Str::uuid(), $this->kasir);
    }

    public function test_the_owner_saves_tiers_and_one_price_row_holds_the_whole_price_list(): void
    {
        $before = PriceChange::count();

        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->call('edit', $this->pcs->product_id)
            ->assertSet('units.0.tiers', self::TIERS)
            ->set('units.0.sell_price', '3600')
            ->call('addTier', 0)
            ->set('units.0.tiers.2.min_qty', '24')
            ->set('units.0.tiers.2.unit_price', '2900')
            ->call('save')
            ->assertHasNoErrors();

        $tiers = [...self::TIERS, ['min_qty' => 24, 'unit_price' => 2900]];
        $this->assertSame($tiers, $this->pcs->refresh()->tiers);
        $this->assertSame($before + 1, PriceChange::count()); // a sell price and a tier change together: one row
        $row = PriceChange::latest('id')->first();
        $this->assertSame([3600, $tiers], [$row->sell_price, $row->tiers]);
    }

    public function test_a_tier_change_alone_writes_a_price_row_and_removing_all_tiers_writes_an_empty_one(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(Products::class)
            ->call('edit', $this->pcs->product_id)
            ->set('units.0.tiers.1.unit_price', '2800')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame([3500, [self::TIERS[0], ['min_qty' => 12, 'unit_price' => 2800]]], array_values(PriceChange::latest('id')->first()->only('sell_price', 'tiers')));

        Livewire::test(Products::class)
            ->call('edit', $this->pcs->product_id)
            ->call('removeTier', 0, 1)
            ->call('removeTier', 0, 0)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame([], $this->pcs->refresh()->tiers);
        $this->assertSame([3500, []], array_values(PriceChange::latest('id')->first()->only('sell_price', 'tiers')));
        $this->assertSame(4, PriceChange::where('product_unit_id', $this->pcs->id)->count()); // creation, setUp's tiers, the change, the removal

        // Saving with nothing changed writes no row.
        Livewire::test(Products::class)->call('edit', $this->pcs->product_id)->call('save')->assertHasNoErrors();
        $this->assertSame(4, PriceChange::where('product_unit_id', $this->pcs->id)->count()); // creation, setUp's tiers, the change, the removal
    }

    public function test_tiers_must_rise_in_quantity_and_fall_in_price_below_the_sell_price_else_they_are_refused(): void
    {
        $before = PriceChange::count();
        $this->actingAs($this->owner);
        $edit = fn (array $tiers) => Livewire::test(Products::class)->call('edit', $this->pcs->product_id)->set('units.0.tiers', $tiers)->call('save');

        $edit([['min_qty' => 6, 'unit_price' => 3200], ['min_qty' => 6, 'unit_price' => 3000]])
            ->assertHasErrors(['units.0.tiers.1.min_qty' => 'gt']);
        $edit([['min_qty' => 6, 'unit_price' => 3200], ['min_qty' => 12, 'unit_price' => 3200]])
            ->assertHasErrors(['units.0.tiers.1.unit_price' => 'lt']);
        $edit([['min_qty' => 6, 'unit_price' => 3500]])
            ->assertHasErrors(['units.0.tiers.0.unit_price' => 'lt']);
        $edit([['min_qty' => 1, 'unit_price' => 3000]])
            ->assertHasErrors(['units.0.tiers.0.min_qty' => 'min']);
        $edit([['min_qty' => 6, 'unit_price' => 0]])
            ->assertHasErrors(['units.0.tiers.0.unit_price' => 'min']);
        $edit([['min_qty' => '6,5', 'unit_price' => '']])
            ->assertHasErrors(['units.0.tiers.0.min_qty' => 'integer', 'units.0.tiers.0.unit_price' => 'required']);
        $edit(array_map(fn ($i) => ['min_qty' => 2 + $i, 'unit_price' => 3400 - $i * 100], range(0, 5)))
            ->assertHasErrors(['units.0.tiers' => 'max']);

        // The message is translated.
        $this->assertSame('Harga grosir harus lebih rendah dari harga jual dan dari harga grosir sebelumnya.',
            $edit([['min_qty' => 6, 'unit_price' => 3500]])->errors()->first('units.0.tiers.0.unit_price'));

        $this->assertSame(self::TIERS, $this->pcs->refresh()->tiers);
        $this->assertSame($before, PriceChange::count());
    }

    public function test_price_history_and_the_till_catalog_carry_the_tiers(): void
    {
        $this->assertSame(self::TIERS, PriceHistory::at($this->pcs->id, now())->tiers);

        $unit = TillCatalog::for($this->kasir)['products'][0]['units'][0];
        $this->assertSame([$this->pcs->id, 3500, self::TIERS], [$unit['id'], $unit['sell_price'], $unit['tiers']]);
    }

    public function test_online_checkout_sells_at_the_highest_tier_reached_and_records_tier(): void
    {
        $item = $this->sell($this->kasir, [[$this->pcs, 12]])->items()->sole();

        $this->assertSame([3000, 'tier', 36000, null], [$item->unit_price, $item->price_source, $item->net_total, $item->promo_id]);
        $this->assertSame([3500, 'normal'], array_values($this->sell($this->kasir, [[$this->pcs, 5]])->items()->sole()->only('unit_price', 'price_source')));
    }

    public function test_online_checkout_takes_the_lower_of_tier_and_promo_and_the_promo_on_a_tie(): void
    {
        $promo = Promo::factory()->create(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]); // 10%
        $promo->products()->attach($this->pcs->product_id);

        // 6 pcs: promo 21000 − 2100 = 18900 beats tier 6 × 3200 = 19200.
        $item = $this->sell($this->kasir, [[$this->pcs, 6]])->items()->sole();
        $this->assertSame([3500, 'promo', 2100, $promo->id], [$item->unit_price, $item->price_source, $item->item_discount, $item->promo_id]);

        // 12 pcs: tier 12 × 3000 = 36000 beats promo 42000 − 4200 = 37800.
        $item = $this->sell($this->kasir, [[$this->pcs, 12]])->items()->sole();
        $this->assertSame([3000, 'tier', 0, null], [$item->unit_price, $item->price_source, $item->item_discount, $item->promo_id]);

        // 10 × 3150 = 31500 = promo 35000 − 3500: the promo wins the tie.
        $this->pcs->update(['tiers' => [['min_qty' => 10, 'unit_price' => 3150]]]);
        $item = $this->sell($this->kasir, [[$this->pcs, 10]])->items()->sole();
        $this->assertSame(['promo', $promo->id], [$item->price_source, $item->promo_id]);
    }

    public function test_the_manual_discount_limit_is_measured_on_the_tier_priced_line(): void
    {
        DiscountLimitChange::create(['limit_bp' => 1000, 'effective_at' => now()->subHour(), 'created_by' => $this->owner->id]);

        // 6 pcs at the tier: 19200, so 10% is Rp1.920. On the sell price (21000) Rp2.000 would pass.
        $item = $this->sell($this->kasir, [[$this->pcs, 6, ['type' => 'nominal', 'value' => 1920]]])->items()->sole();
        $this->assertSame(['tier', 1920, 17280], [$item->price_source, $item->item_discount, $item->net_total]);

        try {
            $this->sell($this->kasir, [[$this->pcs, 6, ['type' => 'nominal', 'value' => 2000]]]);
            $this->fail('The checkout was accepted.');
        } catch (CheckoutRejected $e) {
            $this->assertSame(CheckoutRejected::DISCOUNT_LIMIT, $e->reason);
        }
    }

    public function test_an_offline_sale_priced_on_yesterdays_tiers_passes_after_todays_change(): void
    {
        $soldAt = now()->subHours(3);
        $this->pcs->update(['tiers' => [['min_qty' => 6, 'unit_price' => 3100]]]); // today, after the sale

        $result = $this->sync($this->payload(6, 3200, 19200, $soldAt));

        $this->assertSame(SyncResult::CREATED, $result->status);
        $item = $result->sale->items()->sole();
        $this->assertSame([3200, 'tier', 19200], [$item->unit_price, $item->price_source, $item->net_total]);
    }

    public function test_a_tampered_tier_price_is_rejected_as_price_mismatch(): void
    {
        // Today's tier on a sale made before it took effect.
        $soldAt = now()->subHours(3);
        $this->pcs->update(['tiers' => [['min_qty' => 6, 'unit_price' => 3100]]]);
        $this->assertRejected($this->sync($this->payload(6, 3100, 18600, $soldAt)), 'price_mismatch');

        // A made-up unit price with the right total.
        $this->assertRejected($this->sync($this->payload(6, 3000, 19200, $soldAt)), 'price_mismatch');

        // The sell price where the tier applies.
        $this->assertRejected($this->sync($this->payload(6, 3500, 19200, $soldAt)), 'price_mismatch');
    }

    private function sync(array $payload): SyncResult
    {
        return app(SyncOfflineSale::class)->handle($payload, $this->device, $this->kasir);
    }

    private function assertRejected(SyncResult $result, string $reason): void
    {
        $this->assertSame([SyncResult::REJECTED, $reason], [$result->status, $result->reason_code]);
    }

    /** One line of the pcs unit as the till sends it offline, paid exactly. */
    private function payload(int $quantity, int $unitPrice, int $total, CarbonInterface $soldAt): array
    {
        return [
            'checkout_key' => (string) Str::uuid(),
            'device_id' => $this->device->id,
            'sold_at' => $soldAt->toIso8601String(),
            'cashier_id' => $this->kasir->id,
            'lines' => [['product_unit_id' => $this->pcs->id, 'quantity' => $quantity, 'unit_price' => $unitPrice, 'promo_id' => null, 'manual_discount' => null]],
            'transaction_discount' => null,
            'payment' => ['method' => 'tunai', 'paid' => $total],
            'client_total' => $total,
        ];
    }
}
