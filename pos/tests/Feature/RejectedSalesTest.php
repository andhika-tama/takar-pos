<?php

namespace Tests\Feature;

use App\Actions\CloseDay;
use App\Actions\CorrectSale;
use App\Actions\ResolveRejectedSync;
use App\Actions\SyncOfflineSale;
use App\Livewire\RejectedSales;
use App\Livewire\Sales\Index;
use App\Models\DayClosing;
use App\Models\Device;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\RejectedSync;
use App\Models\RejectedSyncResolution;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** REV-1, OFF-9, OFF-10, OFF-12: the Owner sees offline sales marked, rejected sales, and Tunai that came in after tutup kasir. */
class RejectedSalesTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    private Device $device;

    private ProductUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create(['name' => 'Budi Kasir']);
        $this->device = Device::touchFor((string) Str::uuid(), $this->kasir, 'HP Kasir 1');
        $product = Product::factory()->create(['name' => 'Gula Pasir']);
        $product->baseUnit()->update(['sell_price' => 1000]);
        PriceChange::where('product_unit_id', $product->baseUnit()->id)->update(['effective_at' => now()->subDays(2)]);
        StockMovement::record($product, 100, 'adjustment', $this->owner, 'Stok awal');
        $this->unit = $product->baseUnit()->refresh();
    }

    private function sync(int $quantity = 2, array $overrides = [], ?User $session = null): Sale
    {
        $total = $quantity * 1000;
        $payload = $overrides + [
            'checkout_key' => (string) Str::uuid(),
            'device_id' => $this->device->id,
            'sold_at' => now()->subHour()->toIso8601String(),
            'cashier_id' => $this->kasir->id,
            'lines' => [['product_unit_id' => $this->unit->id, 'quantity' => $quantity, 'unit_price' => 1000, 'promo_id' => null, 'manual_discount' => null]],
            'transaction_discount' => null,
            'payment' => ['method' => 'tunai', 'paid' => $total],
            'client_total' => $total,
        ];

        return app(SyncOfflineSale::class)->handle($payload, $this->device, $session ?? $this->kasir)->sale;
    }

    private function reject(array $overrides = []): RejectedSync
    {
        return RejectedSync::create($overrides + [
            'checkout_key' => (string) Str::uuid(),
            'device_id' => $this->device->id,
            'reason_code' => RejectedSync::PRICE_MISMATCH,
            'received_at' => now(),
            'payload' => [
                'cashier_id' => $this->kasir->id,
                'payment' => ['method' => 'qris', 'confirmed' => true],
                'client_total' => 5000,
                'lines' => [['product_unit_id' => $this->unit->id, 'quantity' => 5, 'unit_price' => 1000]],
            ],
        ]);
    }

    public function test_an_offline_sale_shows_its_device_and_both_times_and_an_online_sale_does_not(): void
    {
        $offline = $this->sync();
        $online = $this->sell($this->kasir, [[$this->unit, 1]]);

        $html = Livewire::actingAs($this->owner)->test(Index::class)->assertSee('HP Kasir 1')
            ->assertSee(__('Device time'))->assertSee(__('Received'))->html();

        $this->assertStringContainsString('09.00', str_replace(':', '.', $html)); // sold_at an hour before the receive time
        $this->actingAs($this->owner)->get("/sales/{$offline->id}")->assertOk()->assertSee('HP Kasir 1')->assertSee(__('Device time'));
        $this->get("/sales/{$online->id}")->assertOk()->assertDontSee(__('Device time'));
    }

    public function test_a_clock_flagged_sale_is_marked_with_the_time_the_device_claimed(): void
    {
        $sale = $this->sync(1, ['sold_at' => now()->subDays(3)->toIso8601String()]);
        $this->assertTrue($sale->refresh()->clock_flagged);
        $claimed = waktu(now()->subDays(3), 'Asia/Jakarta');

        Livewire::actingAs($this->owner)->test(Index::class)->assertSeeInOrder([__('Device time'), $claimed, __('Device clock wrong')]);
        $this->get("/sales/{$sale->id}")->assertSeeInOrder([__('Device time'), $claimed, __('Device clock wrong')]);
    }

    public function test_a_sale_by_an_inactive_kasir_is_marked(): void
    {
        $this->kasir->forceFill(['active' => false])->save();
        $sale = $this->sync(1, [], $this->owner);
        $this->assertTrue($sale->refresh()->cashier_flagged);

        Livewire::actingAs($this->owner)->test(Index::class)->assertSee(__('Kasir was inactive when this synced'));
        $this->get("/sales/{$sale->id}")->assertSee(__('Kasir was inactive when this synced'));
    }

    public function test_the_rejected_list_shows_reason_and_a_payload_summary_newest_first(): void
    {
        $this->reject(['received_at' => now()->subDay(), 'reason_code' => RejectedSync::UNKNOWN_PRODUCT]);
        $this->reject();

        $page = Livewire::actingAs($this->owner)->test(RejectedSales::class)
            ->assertSee('HP Kasir 1')->assertSee(__('The prices did not match the prices at the time of sale.'))
            ->assertSee('Budi Kasir')->assertSeeInOrder(['Gula Pasir', '>5 pcs<', '>5.000<'], false)->assertSee(rupiah(5000))->assertSee(__('QRIS'))
            ->assertDontSee('checkout_key')->assertDontSee('"lines"');
        $page->assertSeeInOrder([__('The prices did not match the prices at the time of sale.'), __('A product was not on sale at the time of sale.')]);
    }

    public function test_a_malformed_payload_does_not_break_the_list(): void
    {
        $this->reject(['reason_code' => RejectedSync::INVALID_PAYLOAD, 'payload' => ['lines' => 'x', 'cashier_id' => 999999]]);

        Livewire::actingAs($this->owner)->test(RejectedSales::class)->assertOk()->assertSee(__('The sale data is not valid.'));
    }

    public function test_a_rejected_key_that_also_has_a_sale_is_hidden(): void
    {
        $sale = $this->sync();
        $this->reject(['checkout_key' => $sale->checkout_key, 'reason_code' => RejectedSync::DISCOUNT_LIMIT]);

        Livewire::actingAs($this->owner)->test(RejectedSales::class)->assertDontSee(__('The discount was above the limit at the time of sale.'));
    }

    public function test_the_owner_marks_a_rejected_sale_handled_and_it_leaves_the_open_list_and_counts(): void
    {
        $handled = $this->reject(['reason_code' => RejectedSync::UNKNOWN_PRODUCT]);
        $this->reject();
        $this->assertSame(2, RejectedSync::openCount());

        Livewire::actingAs($this->owner)->test(RejectedSales::class)
            ->call('confirmResolve', $handled->id)->assertSee(__('Mark this rejected sale as handled?'))
            ->set('note', 'Sudah ditagih ulang')
            ->call('resolve', $handled->id)->assertHasNoErrors()
            ->assertDontSee(__('A product was not on sale at the time of sale.'))
            ->assertSee(__('The prices did not match the prices at the time of sale.'))
            // Handled ones stay viewable, with who and when.
            ->set('resolved', true)
            ->assertSee(__('A product was not on sale at the time of sale.'))
            ->assertDontSee(__('The prices did not match the prices at the time of sale.'))
            ->assertSee(__('Handled by :name, :time.', ['name' => $this->owner->name, 'time' => waktu(now(), 'Asia/Jakarta')]))
            ->assertSee('Sudah ditagih ulang');

        $resolution = RejectedSyncResolution::sole();
        $this->assertSame([$handled->id, $this->owner->id, 'Sudah ditagih ulang'], [$resolution->rejected_sync_id, $resolution->resolved_by, $resolution->note]);
        $this->assertTrue($resolution->resolved_at->equalTo(now()));
        $this->assertSame(1, RejectedSync::openCount());
        $this->assertSame(2, RejectedSync::count()); // the evidence stays
        $audit = DB::table('audit_entries')->where('action', 'rejected_sync.resolved')->sole();
        $this->assertSame([RejectedSync::class, $handled->id, $this->owner->id], [$audit->subject_type, $audit->subject_id, $audit->user_id]);
    }

    public function test_the_two_segments_count_open_and_handled_rejections(): void
    {
        $handled = $this->reject(['reason_code' => RejectedSync::UNKNOWN_PRODUCT]);
        $this->reject();
        $this->reject();
        app(ResolveRejectedSync::class)->handle($handled, null, $this->owner);

        Livewire::actingAs($this->owner)->test(RejectedSales::class)->assertViewHas('counts', [2, 1])
            ->set('resolved', true)->assertViewHas('counts', [2, 1]);
    }

    public function test_a_kasir_cannot_mark_a_rejected_sale_handled(): void
    {
        $row = $this->reject();

        try {
            app(ResolveRejectedSync::class)->handle($row, null, $this->kasir);
            $this->fail('A Kasir marked a rejected sale handled.');
        } catch (AuthorizationException) {
        }

        $this->assertSame(0, RejectedSyncResolution::count());
        $this->assertSame(1, RejectedSync::openCount());
    }

    public function test_handling_twice_keeps_the_first_and_a_long_note_is_refused(): void
    {
        $row = $this->reject();
        Livewire::actingAs($this->owner)->test(RejectedSales::class)
            ->call('confirmResolve', $row->id)->set('note', str_repeat('x', 201))->call('resolve', $row->id)->assertHasErrors('note');
        $this->assertSame(0, RejectedSyncResolution::count());

        app(ResolveRejectedSync::class)->handle($row, 'Pertama', $this->owner);
        $this->expectException(ValidationException::class);
        try {
            app(ResolveRejectedSync::class)->handle($row, 'Kedua', $this->owner);
        } finally {
            $this->assertSame('Pertama', RejectedSyncResolution::sole()->note);
        }
    }

    public function test_only_the_owner_sees_rejected_sales(): void
    {
        $this->actingAs($this->kasir)->get('/sales/rejected')->assertForbidden();
        $this->actingAs($this->owner)->get('/sales/rejected')->assertOk();
        Livewire::actingAs($this->kasir)->test(RejectedSales::class)->assertForbidden();
    }

    public function test_late_tunai_for_a_closed_date_shows_masuk_setelah_tutup_and_updates_the_variance_only_on_screen(): void
    {
        $this->sell($this->kasir, [[$this->unit, 3]]); // 3000 Tunai on the till
        $closing = app(CloseDay::class)->handle(CarbonImmutable::parse('2026-12-13'), 10000, 12500, null, $this->kasir);
        $this->assertSame([13000, -500], [$closing->expected_cash, $closing->cash_variance]);

        $this->travel(5)->minutes();
        $this->sync(2, ['sold_at' => now()->subMinutes(30)->toIso8601String()]); // 2000 Tunai, sold before the close, received after

        $this->assertSame(['count' => 1, 'total' => 2000], $closing->refresh()->lateTunai());
        // Counted 12500 against expected 13000 + 2000 late = short 2500 (the stored variance is short 500).
        Livewire::actingAs($this->owner)->test(\App\Livewire\DayClosing::class)->set('business_date', '2026-12-13')
            ->assertSeeInOrder([__('Received after closing'), rupiah(2000), __('Difference including these'), __('Short :amount', ['amount' => rupiah(2500)])]);

        $closing->refresh();
        $this->assertSame([12500, 13000, -500], [$closing->counted_cash, $closing->expected_cash, $closing->cash_variance]);
        $this->assertSame(1, DayClosing::count());
    }

    public function test_a_late_tunai_sale_voided_afterwards_still_shows_in_its_own_closing(): void
    {
        $closing = app(CloseDay::class)->handle(CarbonImmutable::parse('2026-12-13'), 0, 0, null, $this->kasir);
        $this->travel(5)->minutes();
        $sale = $this->sync(2, ['sold_at' => now()->subMinutes(30)->toIso8601String()]);
        app(CorrectSale::class)->void($sale, 'Salah input', $this->owner); // its refund belongs to the void's own date

        $this->assertSame(['count' => 1, 'total' => 2000], $closing->refresh()->lateTunai());
    }

    public function test_a_late_qris_sale_is_not_in_the_tunai_late_section(): void
    {
        app(CloseDay::class)->handle(CarbonImmutable::parse('2026-12-13'), 0, 0, null, $this->kasir);
        $this->travel(5)->minutes();
        $this->sync(2, ['sold_at' => now()->subMinutes(30)->toIso8601String(), 'payment' => ['method' => 'qris', 'confirmed' => true]]);

        $this->assertSame(['count' => 0, 'total' => 0], DayClosing::sole()->lateTunai());
    }

    /** Plan D23: only sales made before the count are late; one rung up after tutup kasir belongs to no closing yet. */
    public function test_an_online_tunai_sale_after_closing_is_not_in_the_late_section(): void
    {
        app(CloseDay::class)->handle(CarbonImmutable::parse('2026-12-13'), 0, 0, null, $this->kasir);
        $this->travel(5)->minutes();
        $this->sell($this->kasir, [[$this->unit, 2]]);
        $this->sync(1, ['sold_at' => now()->subMinute()->toIso8601String()]); // offline, but also sold after the count

        $this->assertSame(['count' => 0, 'total' => 0], DayClosing::sole()->lateTunai());
        Livewire::actingAs($this->owner)->test(\App\Livewire\DayClosing::class)->set('business_date', '2026-12-13')->assertDontSee(__('Received after closing'));
    }

    public function test_a_day_without_late_sales_shows_no_late_section(): void
    {
        $this->sell($this->kasir, [[$this->unit, 1]]);
        app(CloseDay::class)->handle(CarbonImmutable::parse('2026-12-13'), 0, 1000, null, $this->kasir);

        Livewire::actingAs($this->owner)->test(\App\Livewire\DayClosing::class)->set('business_date', '2026-12-13')->assertDontSee(__('Received after closing'));
    }
}
