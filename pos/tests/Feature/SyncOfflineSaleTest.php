<?php

namespace Tests\Feature;

use App\Actions\SyncOfflineSale;
use App\Actions\SyncResult;
use App\Models\Device;
use App\Models\DiscountLimitChange;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\RejectedSync;
use App\Models\Sale;
use App\Models\StockGap;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** OFF-4, OFF-8..OFF-10, OFF-12: an offline sale checked at its sale time and recorded once, even when stock is short. */
class SyncOfflineSaleTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create();
        $this->device = Device::touchFor((string) Str::uuid(), $this->kasir);
    }

    public function test_an_offline_sale_is_recorded_with_its_device_and_device_time(): void
    {
        $unit = $this->stocked(10, 3000);
        $soldAt = now()->subMinutes(10);

        $result = $this->sync($this->payload([[$unit, 2]], 6000, ['sold_at' => $soldAt->toIso8601String()]));

        $this->assertSame(SyncResult::CREATED, $result->status);
        $this->assertSame([], $result->gaps);
        $this->assertNull($result->reason_code);
        $sale = $result->sale->refresh();
        $this->assertSame([$this->device->id, $this->kasir->id, 6000, false, false],
            [$sale->device_id, $sale->cashier_id, $sale->grand_total, $sale->clock_flagged, $sale->cashier_flagged]);
        $this->assertTrue($sale->sold_at->equalTo($soldAt));
        $this->assertTrue($sale->device_sold_at->equalTo($soldAt));
        $this->assertTrue($sale->received_at->equalTo(now()));
        $this->assertSame(3000, $sale->items()->sole()->unit_price);
        $this->assertSame(8, $unit->product->refresh()->stock_on_hand);
        $this->assertSame(0, StockGap::count());
        $this->assertLedgerMatches($unit->product);
    }

    public function test_stock_short_records_the_sale_writes_the_gap_first_and_opens_a_stock_gap(): void
    {
        $unit = $this->stocked(1, 3000);

        $result = $this->sync($this->payload([[$unit, 3]], 9000));

        $this->assertSame(SyncResult::CREATED, $result->status);
        $this->assertSame(1, Sale::count());
        $this->assertSame([['adjustment', 1], ['sync_gap', 2], ['sale', -3]],
            StockMovement::orderBy('id')->get()->map(fn ($m) => [$m->type, $m->quantity])->all());
        $this->assertSame(0, $unit->product->refresh()->stock_on_hand);
        $gap = StockGap::sole();
        $this->assertSame([$unit->product_id, $result->sale->id, $this->device->id, 2, 'open'],
            [$gap->product_id, $gap->sale_id, $gap->device_id, $gap->quantity_short, $gap->status]);
        $this->assertSame([$gap->id], array_map(fn (StockGap $g) => $g->id, $result->gaps));
        $this->assertLedgerMatches($unit->product);
    }

    public function test_a_dus_line_short_by_4_pcs_opens_a_gap_of_4_base_units(): void
    {
        $pcs = $this->stocked(8, 3000);
        $dus = ProductUnit::factory()->for($pcs->product)->create(['name' => 'dus', 'factor' => 12, 'sell_price' => 33000]);

        $result = $this->sync($this->payload([[$dus, 1]], 33000));

        $this->assertSame(SyncResult::CREATED, $result->status);
        $this->assertSame(4, StockGap::sole()->quantity_short);
        $this->assertSame(-12, StockMovement::where('type', 'sale')->sole()->quantity);
        $this->assertSame(0, $pcs->product->refresh()->stock_on_hand);
        $this->assertLedgerMatches($pcs->product);
    }

    public function test_two_products_short_each_get_their_own_gap(): void
    {
        $kopi = $this->stocked(0, 3000);
        $gula = $this->stocked(5, 15000);

        $result = $this->sync($this->payload([[$gula, 7], [$kopi, 2]], 111000));

        $this->assertSame([[$kopi->product_id, 2], [$gula->product_id, 2]],
            collect($result->gaps)->map(fn ($g) => [$g->product_id, $g->quantity_short])->all());
        $this->assertSame([0, 0], [$kopi->product->refresh()->stock_on_hand, $gula->product->refresh()->stock_on_hand]);
        $this->assertLedgerMatches($kopi->product);
        $this->assertLedgerMatches($gula->product);
    }

    public function test_a_unit_price_other_than_the_price_at_sold_at_is_rejected_as_price_mismatch(): void
    {
        $unit = $this->stocked(10, 3000);
        $payload = $this->payload([[$unit, 2, 2500]], 5000);

        $result = $this->sync($payload);

        $this->assertRejected($result, 'price_mismatch');
        $rejected = RejectedSync::sole();
        $this->assertSame([$payload['checkout_key'], $this->device->id, 'price_mismatch'],
            [$rejected->checkout_key, $rejected->device_id, $rejected->reason_code]);
        $this->assertEquals($payload, $rejected->payload);
        $this->assertTrue($rejected->received_at->equalTo(now()));
        $this->assertSame(10, $unit->product->refresh()->stock_on_hand);
    }

    public function test_a_client_total_other_than_the_server_total_is_rejected_as_price_mismatch(): void
    {
        $unit = $this->stocked(10, 3000);

        $this->assertRejected($this->sync($this->payload([[$unit, 2]], 5999)), 'price_mismatch');
    }

    public function test_promos_are_those_in_force_at_sold_at(): void
    {
        $unit = $this->stocked(10, 3000);
        $promo = $this->promo($unit->product, '2026-12-13 09:00', '2026-12-13 09:30');

        // At 09:15 the promo ran: a sale without it is refused, one with it passes.
        $at915 = ['sold_at' => CarbonImmutable::parse('2026-12-13 09:15', 'Asia/Jakarta')->toIso8601String()];
        $this->assertRejected($this->sync($this->payload([[$unit, 2]], 6000, $at915)), 'promo_mismatch');
        $this->assertSame(SyncResult::CREATED, $this->sync($this->payload([[$unit, 2, null, $promo->id]], 5400, $at915))->status);

        // At 09:45 it had ended, though the device still saw it.
        $at945 = ['sold_at' => CarbonImmutable::parse('2026-12-13 09:45', 'Asia/Jakarta')->toIso8601String()];
        $this->assertRejected($this->sync($this->payload([[$unit, 2, null, $promo->id]], 5400, $at945)), 'promo_mismatch');
        $this->assertSame(1, Sale::count());
        $this->assertSame(2, RejectedSync::count());
    }

    public function test_the_discount_limit_is_the_one_in_force_at_sold_at(): void
    {
        $unit = $this->stocked(10, 10000);
        DiscountLimitChange::create(['limit_bp' => 1000, 'effective_at' => now()->subHours(2), 'created_by' => $this->owner->id]);
        DiscountLimitChange::create(['limit_bp' => 5000, 'effective_at' => now()->subMinutes(30), 'created_by' => $this->owner->id]);
        $twentyPercent = ['type' => 'percent', 'value' => 2000];
        $anHourAgo = ['sold_at' => now()->subHour()->toIso8601String()];

        $this->assertRejected($this->sync($this->payload([[$unit, 1, null, null, $twentyPercent]], 8000, $anHourAgo)), 'discount_limit');

        // The Owner is exempt when the Owner both made the sale and is signed in to send it.
        $asOwner = $anHourAgo + ['cashier_id' => $this->owner->id];
        $result = app(SyncOfflineSale::class)->handle($this->payload([[$unit, 1, null, null, $twentyPercent]], 8000, $asOwner), $this->device, $this->owner);
        $this->assertSame(SyncResult::CREATED, $result->status);
    }

    /** SC-8: a Kasir session cannot claim the Owner's exemption by naming the Owner as cashier. */
    public function test_a_kasir_session_naming_the_owner_as_cashier_still_meets_the_discount_limit(): void
    {
        $unit = $this->stocked(10, 10000);
        DiscountLimitChange::create(['limit_bp' => 1000, 'effective_at' => now()->subHours(2), 'created_by' => $this->owner->id]);
        $asOwner = ['cashier_id' => $this->owner->id];

        $this->assertRejected($this->sync($this->payload([[$unit, 1, null, null, ['type' => 'percent', 'value' => 2000]]], 8000, $asOwner)), 'discount_limit');
        $this->assertSame(0, Sale::count());
    }

    public function test_payment_and_shape_problems_are_rejected_as_invalid_payload(): void
    {
        $unit = $this->stocked(10, 3000);
        $promo = $this->promo($unit->product, '2026-12-13 08:00', '2026-12-13 12:00');

        $cases = [
            'tunai short' => $this->payload([[$unit, 2, null, $promo->id]], 5400, ['payment' => ['method' => 'tunai', 'paid' => 5000]]),
            'qris unconfirmed' => $this->payload([[$unit, 2, null, $promo->id]], 5400, ['payment' => ['method' => 'qris', 'confirmed' => false]]),
            'unknown cashier' => $this->payload([[$unit, 2, null, $promo->id]], 5400, ['cashier_id' => 999999]),
            'discount on a promo line' => $this->payload([[$unit, 2, null, $promo->id, ['type' => 'nominal', 'value' => 100]]], 5300),
            'nominal above its line' => $this->payload([[$unit, 2, null, $promo->id]], 0, ['transaction_discount' => ['type' => 'nominal', 'value' => 9000]]),
        ];

        foreach ($cases as $name => $payload) {
            $this->assertSame('invalid_payload', $this->sync($payload)->reason_code, $name);
        }
        $this->assertSame(5, RejectedSync::where('reason_code', 'invalid_payload')->count());
        $this->assertSame(0, Sale::count());
    }

    public function test_a_unit_missing_or_inactive_at_sold_at_is_rejected_as_unknown_product(): void
    {
        $unit = $this->stocked(10, 3000);
        $gone = $this->stocked(10, 3000);
        $gone->product->forceFill(['deactivated_at' => now()->subHour()])->save();
        $dus = ProductUnit::factory()->for($unit->product)->create(['factor' => 10, 'sell_price' => 28000]);
        $dus->forceFill(['deactivated_at' => now()->subHour()])->save();
        $missing = new ProductUnit(['sell_price' => 3000]);
        $missing->id = 999999;

        $this->assertRejected($this->sync($this->payload([[$unit, 1], [$missing, 1]], 6000)), 'unknown_product');
        $this->assertRejected($this->sync($this->payload([[$gone, 1]], 3000)), 'unknown_product');
        $this->assertRejected($this->sync($this->payload([[$dus, 1]], 28000)), 'unknown_product');
    }

    /** Review Focus 5. */
    public function test_a_product_deactivated_and_repriced_after_sold_at_still_passes_at_its_old_price(): void
    {
        $unit = $this->stocked(10, 3000);
        $soldAt = now()->subHours(3);
        $this->travel(1)->hour();
        $unit->update(['sell_price' => 3500]);
        $unit->product->forceFill(['deactivated_at' => now()])->save();
        $this->travel(1)->hour();

        $result = $this->sync($this->payload([[$unit, 2, 3000]], 6000, ['sold_at' => $soldAt->toIso8601String()]));

        $this->assertSame(SyncResult::CREATED, $result->status);
        $this->assertSame(3000, $result->sale->items()->sole()->unit_price);
    }

    public function test_the_same_key_twice_is_a_duplicate_of_the_first_sale(): void
    {
        $unit = $this->stocked(10, 3000);
        $payload = $this->payload([[$unit, 2]], 6000);

        $first = $this->sync($payload);
        $again = $this->sync($payload);

        $this->assertSame([SyncResult::CREATED, SyncResult::DUPLICATE], [$first->status, $again->status]);
        $this->assertTrue($again->sale->is($first->sale));
        $this->assertSame(1, Sale::count());
        $this->assertSame(8, $unit->product->refresh()->stock_on_hand);
    }

    public function test_a_key_already_used_online_is_a_duplicate_of_that_sale(): void
    {
        $unit = $this->stocked(10, 3000);
        $online = $this->sell($this->kasir, [[$unit, 1]]);

        $result = $this->sync($this->payload([[$unit, 1]], 3000, ['checkout_key' => $online->checkout_key]));

        $this->assertSame(SyncResult::DUPLICATE, $result->status);
        $this->assertTrue($result->sale->is($online));
        $this->assertSame(1, Sale::count());
        $this->assertSame(9, $unit->product->refresh()->stock_on_hand);
    }

    public function test_a_rejected_key_sent_again_gets_the_same_rejection_and_no_second_row(): void
    {
        $unit = $this->stocked(10, 3000);
        $payload = $this->payload([[$unit, 2, 2500]], 5000);

        $this->assertRejected($this->sync($payload), 'price_mismatch');
        // Even a corrected body cannot reuse a refused key.
        $this->assertRejected($this->sync($this->payload([[$unit, 2]], 6000, ['checkout_key' => $payload['checkout_key']])), 'price_mismatch');

        $this->assertSame(1, RejectedSync::count());
        $this->assertSame(0, Sale::count());
    }

    public function test_a_refusal_that_loses_a_race_with_an_online_sale_of_the_key_answers_duplicate(): void
    {
        $unit = $this->stocked(10, 3000);
        $payload = $this->payload([[$unit, 1, 2500]], 2500);
        // The online sale of this key commits after the sync's first check and before its refusal is stored.
        $online = null;
        RejectedSync::creating(function () use (&$online, $unit, $payload) {
            $online ??= $this->sell($this->kasir, [[$unit, 1]], ['checkout_key' => $payload['checkout_key']]);
        });

        $result = $this->sync($payload);

        $this->assertSame(SyncResult::DUPLICATE, $result->status);
        $this->assertTrue($result->sale->is($online));
        $this->assertSame(1, Sale::count());
        $this->assertSame(1, RejectedSync::count()); // insert-only: the row stays
    }

    public function test_rejected_syncs_are_insert_only(): void
    {
        $unit = $this->stocked(10, 3000);
        $this->sync($this->payload([[$unit, 1]], 1));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('rejected_syncs is insert-only: UPDATE refused');
        DB::statement('UPDATE rejected_syncs SET id = id');
    }

    public function test_a_clock_25_hours_behind_uses_the_receive_time_and_is_flagged(): void
    {
        $unit = $this->stocked(10, 3000);
        $deviceTime = now()->subHours(25);

        $sale = $this->sync($this->payload([[$unit, 1]], 3000, ['sold_at' => $deviceTime->toIso8601String()]))->sale->refresh();

        $this->assertTrue($sale->clock_flagged);
        $this->assertTrue($sale->sold_at->equalTo(now()));
        $this->assertTrue($sale->received_at->equalTo(now()));
        $this->assertTrue($sale->device_sold_at->equalTo($deviceTime)); // REV-1: the device's claim is kept
    }

    public function test_a_clock_within_24_hours_behind_keeps_the_device_time(): void
    {
        $unit = $this->stocked(10, 3000);
        $soldAt = now()->subHours(24)->addMinute();

        $sale = $this->sync($this->payload([[$unit, 1]], 3000, ['sold_at' => $soldAt->toIso8601String()]))->sale->refresh();

        $this->assertFalse($sale->clock_flagged);
        $this->assertTrue($sale->sold_at->equalTo($soldAt));
    }

    public function test_a_future_sold_at_beyond_the_60_second_grace_is_flagged(): void
    {
        $unit = $this->stocked(10, 3000);

        $ahead = $this->sync($this->payload([[$unit, 1]], 3000, ['sold_at' => now()->addMinutes(5)->toIso8601String()]))->sale->refresh();
        $withinGrace = $this->sync($this->payload([[$unit, 1]], 3000, ['sold_at' => now()->addSeconds(30)->toIso8601String()]))->sale->refresh();

        $this->assertTrue($ahead->clock_flagged);
        $this->assertTrue($ahead->sold_at->equalTo(now()));
        $this->assertFalse($withinGrace->clock_flagged);
        $this->assertTrue($withinGrace->sold_at->equalTo(now()->addSeconds(30)));
    }

    public function test_a_flagged_sale_is_priced_at_the_receive_time(): void
    {
        $unit = $this->stocked(10, 3000);
        $soldAt = now()->subHours(30);
        $unit->update(['sell_price' => 3500]); // now, so after the device's (wrong) sale time

        $this->assertRejected($this->sync($this->payload([[$unit, 1, 3000]], 3000, ['sold_at' => $soldAt->toIso8601String()])), 'price_mismatch');
        $this->assertSame(SyncResult::CREATED, $this->sync($this->payload([[$unit, 1, 3500]], 3500, ['sold_at' => $soldAt->toIso8601String()]))->status);
    }

    public function test_sold_at_in_another_offset_is_stored_as_the_same_instant(): void
    {
        $unit = $this->stocked(10, 3000);
        $soldAt = now()->subMinutes(10);

        $sale = $this->sync($this->payload([[$unit, 1]], 3000, ['sold_at' => $soldAt->utc()->format('Y-m-d\TH:i:s\Z')]))->sale->refresh();

        $this->assertTrue($sale->sold_at->equalTo($soldAt));
    }

    public function test_a_deactivated_kasir_still_has_the_sale_accepted_and_flagged(): void
    {
        $unit = $this->stocked(10, 3000);
        $this->kasir->forceFill(['active' => false])->save();

        // The session user (the Owner, signed in on the device) only authorises the sync.
        $result = app(SyncOfflineSale::class)->handle($this->payload([[$unit, 1]], 3000), $this->device, $this->owner);

        $this->assertSame(SyncResult::CREATED, $result->status);
        $sale = $result->sale->refresh();
        $this->assertSame($this->kasir->id, $sale->cashier_id);
        $this->assertTrue($sale->cashier_flagged);
    }

    public function test_device_touch_for_registers_once_then_touches(): void
    {
        $id = (string) Str::uuid();

        $first = Device::touchFor(strtoupper($id), $this->kasir);
        $this->travel(5)->minutes();
        $again = Device::touchFor($id, $this->owner, 'HP kasir');

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame([$id, $this->owner->id, 'HP kasir'], [$again->id, $again->user_id, $again->label]);
        $this->assertTrue($again->last_seen_at->equalTo(now()));
        $this->assertSame(1, Device::whereKey($id)->count());
    }

    private function sync(array $payload): SyncResult
    {
        return app(SyncOfflineSale::class)->handle($payload, $this->device, $this->kasir);
    }

    private function assertRejected(SyncResult $result, string $reason): void
    {
        $this->assertSame([SyncResult::REJECTED, $reason, null], [$result->status, $result->reason_code, $result->sale]);
    }

    /** The base unit of a new product at $price, with $stock on hand. */
    private function stocked(int $stock, int $price): ProductUnit
    {
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => $price]);
        // Priced since two days ago, so a sale with an earlier device time finds its price.
        PriceChange::where('product_unit_id', $product->baseUnit()->id)->update(['effective_at' => now()->subDays(2)]);
        if ($stock > 0) {
            StockMovement::record($product, $stock, 'adjustment', $this->owner, 'Stok awal');
        }

        return $product->baseUnit();
    }

    /**
     * The body the till sends, sold now by the Kasir and paid exactly.
     *
     * @param  list<array{0: ProductUnit, 1: int, 2?: int|null, 3?: int|null, 4?: array|null}>  $lines  unit, quantity, unit price (default: the unit's), promo id, manual discount
     */
    private function payload(array $lines, int $total, array $overrides = []): array
    {
        return $overrides + [
            'checkout_key' => (string) Str::uuid(),
            'device_id' => $this->device->id,
            'sold_at' => now()->toIso8601String(),
            'cashier_id' => $this->kasir->id,
            'lines' => array_map(fn (array $line) => [
                'product_unit_id' => $line[0]->id,
                'quantity' => $line[1],
                'unit_price' => $line[2] ?? $line[0]->sell_price,
                'promo_id' => $line[3] ?? null,
                'manual_discount' => $line[4] ?? null,
            ], $lines),
            'transaction_discount' => null,
            'payment' => ['method' => 'tunai', 'paid' => $total],
            'client_total' => $total,
        ];
    }

    /** A 10% promo on $product. */
    private function promo(Product $product, string $starts, string $ends): Promo
    {
        $promo = Promo::factory()->create([
            'starts_at' => CarbonImmutable::parse($starts, 'Asia/Jakarta'),
            'ends_at' => CarbonImmutable::parse($ends, 'Asia/Jakarta'),
        ]);
        $promo->products()->attach($product->id);

        return $promo;
    }

    private function assertLedgerMatches(Product $product): void
    {
        $this->assertSame($product->refresh()->stock_on_hand, (int) $product->stockMovements()->sum('quantity'));
    }
}
