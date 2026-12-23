<?php

namespace Tests\Feature;

use App\Actions\CloseDay;
use App\Actions\CloseStockGap;
use App\Actions\SyncOfflineSale;
use App\Livewire\DayClosing;
use App\Livewire\StockGaps;
use App\Models\Device;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\RejectedSync;
use App\Models\ShopSetting;
use App\Models\StockGap;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\ReviewNotices;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** REV-2, REV-3, SC-2, ruling M4-14: the Owner reviews and closes stock gaps; open gaps and rejected sales show where the Owner looks. */
class StockGapTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $kasir;

    private Device $device;

    private ProductUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create();
        $this->device = Device::touchFor((string) Str::uuid(), $this->kasir);
        $this->unit = $this->stocked(1);
    }

    public function test_close_stock_gap_locks_the_product_for_no_key_update(): void
    {
        $this->actingAs($this->owner);
        $gap = $this->gapOf($this->unit, 3);

        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = strtolower($q->sql);
        });
        app(CloseStockGap::class)->handle($gap, 4, 'Hitung rak', $this->owner);

        $locks = array_filter($sql, fn ($q) => str_contains($q, 'from "products"') && str_contains($q, 'for '));
        $this->assertNotEmpty($locks);
        foreach ($locks as $q) {
            $this->assertStringContainsString('for no key update', $q);
        }
    }

    public function test_closing_sets_stock_to_the_count_by_an_adjustment_and_writes_the_audit_entry(): void
    {
        $this->actingAs($this->owner); // the audit entry names the signed-in user
        $gap = $this->gapOf($this->unit, 3); // stock 1, sold 3: short 2, stock 0
        $this->assertSame(0, $this->unit->product->refresh()->stock_on_hand);

        app(CloseStockGap::class)->handle($gap, 4, 'Hitung rak', $this->owner);

        $gap->refresh();
        $this->assertSame(['closed', 4, $this->owner->id], [$gap->status, $gap->counted_stock, $gap->closed_by]);
        $this->assertTrue($gap->closed_at->equalTo(now()));
        $movement = StockMovement::where('type', 'adjustment')->latest('id')->first();
        $this->assertSame([4, 'Hitung rak', $this->owner->id], [$movement->quantity, $movement->reason, $movement->user_id]);
        $this->assertSame(4, $this->unit->product->refresh()->stock_on_hand);
        $this->assertSame((int) StockMovement::where('product_id', $this->unit->product_id)->sum('quantity'), $this->unit->product->stock_on_hand);
        $audit = DB::table('audit_entries')->where('action', 'stock_gap.closed')->sole();
        $this->assertSame([StockGap::class, $gap->id, $this->owner->id], [$audit->subject_type, $audit->subject_id, $audit->user_id]);
        $this->assertSame('open', json_decode($audit->before)->status);
        $this->assertSame([4, 'Hitung rak'], [json_decode($audit->after)->counted_stock, json_decode($audit->after)->reason]);
    }

    public function test_a_count_below_on_hand_removes_stock_and_a_count_equal_to_on_hand_writes_no_movement(): void
    {
        $unit = $this->stocked(5);
        $gap = $this->gapOf($unit, 7); // stock 0 after the sync
        StockMovement::record($unit->product, 6, 'adjustment', $this->owner, 'Terima'); // on hand 6
        $before = StockMovement::count();

        app(CloseStockGap::class)->handle($gap, 6, 'Cocok', $this->owner);

        $this->assertSame($before, StockMovement::count());
        $this->assertSame('closed', $gap->refresh()->status);
        $this->assertSame(6, $unit->product->refresh()->stock_on_hand);

        $second = $this->gapOf($unit, 9); // on hand 0 again
        app(CloseStockGap::class)->handle($second, 0, 'Habis', $this->owner);
        $this->assertSame(0, $unit->product->refresh()->stock_on_hand);
    }

    public function test_a_count_that_lowers_stock_writes_a_negative_adjustment(): void
    {
        $unit = $this->stocked(2);
        $gap = $this->gapOf($unit, 3);
        StockMovement::record($unit->product, 5, 'adjustment', $this->owner, 'Terima'); // on hand 5

        app(CloseStockGap::class)->handle($gap, 2, 'Hitung', $this->owner);

        $this->assertSame(-3, StockMovement::where('type', 'adjustment')->latest('id')->first()->quantity);
        $this->assertSame(2, $unit->product->refresh()->stock_on_hand);
    }

    public function test_closing_one_gap_leaves_the_others_of_the_product_open(): void
    {
        $first = $this->gapOf($this->unit, 3);
        $second = $this->gapOf($this->unit, 2);

        app(CloseStockGap::class)->handle($first, 5, 'Hitung', $this->owner);

        $this->assertSame(['closed', 'open'], [$first->refresh()->status, $second->refresh()->status]);
        $this->assertSame(1, StockGap::openCount());
    }

    public function test_refusals_change_nothing(): void
    {
        $gap = $this->gapOf($this->unit, 3);
        $cases = [
            'reason' => [fn () => app(CloseStockGap::class)->handle($gap, 2, '  ', $this->owner), ValidationException::class],
            'negative' => [fn () => app(CloseStockGap::class)->handle($gap, -1, 'x', $this->owner), ValidationException::class],
            'kasir' => [fn () => app(CloseStockGap::class)->handle($gap, 2, 'x', $this->kasir), AuthorizationException::class],
        ];
        foreach ($cases as $name => [$call, $exception]) {
            try {
                $call();
                $this->fail("$name was accepted");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e, $name);
            }
        }

        $this->assertSame('open', $gap->refresh()->status);
        $this->assertSame(0, DB::table('audit_entries')->where('action', 'stock_gap.closed')->count());
        $this->assertSame(0, $this->unit->product->refresh()->stock_on_hand);
    }

    public function test_an_already_closed_gap_is_refused(): void
    {
        $gap = $this->gapOf($this->unit, 3);
        app(CloseStockGap::class)->handle($gap, 4, 'Hitung', $this->owner);

        $this->expectException(ValidationException::class);
        app(CloseStockGap::class)->handle($gap->refresh(), 9, 'Lagi', $this->owner);
    }

    public function test_a_stale_gap_object_cannot_close_twice(): void
    {
        $gap = $this->gapOf($this->unit, 3);
        $stale = StockGap::find($gap->id);
        app(CloseStockGap::class)->handle($gap, 4, 'Hitung', $this->owner);

        $this->expectException(ValidationException::class);
        app(CloseStockGap::class)->handle($stale, 9, 'Lagi', $this->owner);
    }

    public function test_the_owner_page_lists_open_gaps_first_and_closes_one_with_a_reason(): void
    {
        $open = $this->gapOf($this->unit, 3);
        $closed = $this->gapOf($this->stocked(1), 2);
        app(CloseStockGap::class)->handle($closed, 3, 'Sudah dihitung', $this->owner);

        $page = Livewire::actingAs($this->owner)->test(StockGaps::class)
            ->assertSee($this->unit->product->name)->assertSee($this->device->label)
            ->assertSee($open->sale->number)
            ->assertSeeInOrder([$this->unit->product->name, $closed->product->name]);

        $page->set("reasons.{$open->id}", '')->set("counted.{$open->id}", '4')->call('close', $open->id)
            ->assertHasErrors(["reasons.{$open->id}"]);
        $this->assertSame('open', $open->refresh()->status);

        $page->set("reasons.{$open->id}", 'Hitung rak')->call('close', $open->id)->assertHasNoErrors();
        $this->assertSame(['closed', 4], [$open->refresh()->status, $open->counted_stock]);
        $this->assertSame(4, $this->unit->product->refresh()->stock_on_hand);
    }

    public function test_only_the_first_open_gap_has_a_primary_button(): void
    {
        $this->gapOf($this->unit, 3);
        $this->gapOf($this->stocked(1), 2);

        $html = Livewire::actingAs($this->owner)->test(StockGaps::class)->html();
        $this->assertSame([1, 1], [substr_count($html, 'tk-btn--primary'), substr_count($html, 'tk-btn--secondary')]);
    }

    public function test_an_action_error_shows_under_that_gaps_counted_field(): void
    {
        $gap = $this->gapOf($this->unit, 3);
        $page = Livewire::actingAs($this->owner)->test(StockGaps::class);
        app(CloseStockGap::class)->handle($gap, 4, 'Hitung', $this->owner); // closed elsewhere while the page is open

        $page->set("counted.{$gap->id}", '2')->set("reasons.{$gap->id}", 'x')->call('close', $gap->id)
            ->assertHasErrors(["counted.{$gap->id}" => __('This stock gap is already closed.')]);
    }

    public function test_the_page_refuses_a_non_integer_count(): void
    {
        $gap = $this->gapOf($this->unit, 3);

        Livewire::actingAs($this->owner)->test(StockGaps::class)
            ->set("counted.{$gap->id}", '-2')->set("reasons.{$gap->id}", 'x')->call('close', $gap->id)
            ->assertHasErrors(["counted.{$gap->id}"])
            ->set("counted.{$gap->id}", '1.5')->call('close', $gap->id)
            ->assertHasErrors(["counted.{$gap->id}"]);
        $this->assertSame('open', $gap->refresh()->status);
    }

    public function test_a_kasir_is_refused_on_the_page_and_in_the_action(): void
    {
        $gap = $this->gapOf($this->unit, 3);

        $this->actingAs($this->kasir)->get(route('stock.gaps'))->assertForbidden();
        Livewire::actingAs($this->kasir)->test(StockGaps::class)->assertForbidden();
        $this->assertSame('open', $gap->refresh()->status);
    }

    public function test_the_dashboard_and_restock_show_open_gaps_and_rejected_sales_and_hide_zero_counts(): void
    {
        foreach ([route('home'), route('restock')] as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk()
                ->assertDontSee(trim(__(':count open stock gaps', ['count' => ''])))->assertDontSee(trim(__(':count rejected offline sales', ['count' => ''])));
        }

        $this->gapOf($this->unit, 3);
        $this->gapOf($this->unit, 2);
        $this->gapOf($this->unit, 2);
        $this->reject();
        $this->reject();
        // Refused here, but the same key was then recorded as a sale: not a rejection any more.
        $this->reject(StockGap::first()->sale->checkout_key);

        foreach ([route('home'), route('restock')] as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk()
                ->assertSee(__(':count open stock gaps', ['count' => 3]))->assertSee(__(':count rejected offline sales', ['count' => 2]));
        }
        // REDESIGN.md section 4: a stock gap is a warning, a rejected sale is danger.
        $this->assertSame(['warning', 'danger'], array_column(ReviewNotices::list(), 'tone'));
    }

    public function test_the_day_closing_result_and_whatsapp_data_carry_the_counts_only_when_above_zero(): void
    {
        $closing = app(CloseDay::class)->handle(CarbonImmutable::parse('2026-12-13'), 0, 0, null, $this->kasir);
        ShopSetting::current()->update(['owner_whatsapp' => '081234567890']);

        Livewire::actingAs($this->owner)->test(DayClosing::class)->set('business_date', '2026-12-13')
            ->assertDontSee(trim(__(':count open stock gaps', ['count' => ''])))->assertDontSee(__('Needs the Owner'))
            ->assertSee('&quot;stock_gaps&quot;:0', false)->assertSee('&quot;rejected_syncs&quot;:0', false);

        $this->gapOf($this->unit, 3);
        $this->reject();
        $this->reject();

        Livewire::actingAs($this->owner)->test(DayClosing::class)->set('business_date', '2026-12-13')
            ->assertSee(__(':count open stock gap', ['count' => 1]))->assertSee(__(':count rejected offline sales', ['count' => 2]))
            ->assertSee('&quot;stock_gaps&quot;:1', false)->assertSee('&quot;rejected_syncs&quot;:2', false);
        $this->assertNotNull($closing->id);
    }

    public function test_two_devices_selling_the_last_unit_leave_one_sale_covered_and_one_open_gap(): void
    {
        $other = Device::touchFor((string) Str::uuid(), $this->kasir);

        $first = app(SyncOfflineSale::class)->handle($this->payload($this->device), $this->device, $this->kasir);
        $second = app(SyncOfflineSale::class)->handle($this->payload($other), $other, $this->kasir);

        $this->assertNotNull($first->sale);
        $this->assertNotNull($second->sale);
        $this->assertSame([], $first->gaps);
        $gap = StockGap::sole();
        $this->assertSame([$second->sale->id, $other->id, 1, 'open'], [$gap->sale_id, $gap->device_id, $gap->quantity_short, $gap->status]);
        $this->assertSame(0, $this->unit->product->refresh()->stock_on_hand);
        $this->assertSame(0, (int) StockMovement::where('product_id', $this->unit->product_id)->sum('quantity'));
        $this->assertSame(1, StockGap::openCount());
    }

    /** A product with $stock on hand, priced 3.000. */
    private function stocked(int $stock): ProductUnit
    {
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => 3000]);
        PriceChange::where('product_unit_id', $product->baseUnit()->id)->update(['effective_at' => now()->subDays(2)]);
        if ($stock > 0) {
            StockMovement::record($product, $stock, 'adjustment', $this->owner, 'Stok awal');
        }

        return $product->baseUnit();
    }

    /** Sells $quantity of the unit offline so that stock is short, and returns the gap that opens. */
    private function gapOf(ProductUnit $unit, int $quantity): StockGap
    {
        $unit->product->refresh();
        $short = max(1, $quantity - $unit->product->stock_on_hand);
        $payload = $this->payload($this->device, $unit, $unit->product->stock_on_hand + $short);
        app(SyncOfflineSale::class)->handle($payload, $this->device, $this->kasir);

        return StockGap::with(['product', 'sale'])->latest('id')->firstOrFail();
    }

    private function payload(Device $device, ?ProductUnit $unit = null, int $quantity = 1): array
    {
        $unit ??= $this->unit;

        return [
            'checkout_key' => (string) Str::uuid(),
            'device_id' => $device->id,
            'sold_at' => now()->toIso8601String(),
            'cashier_id' => $this->kasir->id,
            'lines' => [['product_unit_id' => $unit->id, 'quantity' => $quantity, 'unit_price' => 3000, 'promo_id' => null, 'manual_discount' => null]],
            'transaction_discount' => null,
            'payment' => ['method' => 'tunai', 'paid' => 3000 * $quantity],
            'client_total' => 3000 * $quantity,
        ];
    }

    private function reject(?string $key = null): RejectedSync
    {
        return RejectedSync::create([
            'checkout_key' => $key ?? (string) Str::uuid(), 'device_id' => $this->device->id, 'payload' => [],
            'reason_code' => RejectedSync::PRICE_MISMATCH, 'received_at' => now(),
        ]);
    }
}
