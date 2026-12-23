<?php

namespace Tests\Feature;

use App\Actions\CloseDay;
use App\Actions\CorrectSale;
use App\Actions\ReopenDay;
use App\Livewire\Sales\Index;
use App\Livewire\Sales\Show;
use App\Models\DayClosing;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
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

    public function test_return_asks_for_a_confirmation_that_lists_lines_and_refund_before_anything_is_written(): void
    {
        $sale = $this->sale();
        $line = $sale->items->first();

        $show = Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])
            ->call('returnItems')->assertHasErrors(['reason'])
            ->set('reason', 'Rusak')->call('returnItems')->assertHasErrors(['items'])->assertSet('confirmingReturn', false) // all quantities are zero
            ->set("quantities.{$line->id}", '4')->call('returnItems')->assertHasErrors(['items'])->assertSet('confirmingReturn', false) // more than sold
            ->set("quantities.{$line->id}", 'abc')->call('returnItems')->assertHasErrors(['items'])->assertSee('bilangan bulat')->assertSet('confirmingReturn', false)
            ->set("quantities.{$line->id}", '2')->call('returnItems')->assertHasNoErrors()->assertSet('confirmingReturn', true)
            ->assertSee('Gula Pasir')->assertSee(rupiah(2000));

        $this->assertSame(0, $sale->corrections()->count()); // nothing written yet
        $this->assertSame(17, $this->product->refresh()->stock_on_hand);

        $show->call('cancel')->assertSet('confirmingReturn', false)->assertSet('reason', 'Rusak');
        $this->assertSame(0, $sale->corrections()->count());

        $show->call('returnItems')->call('performReturn')->assertHasNoErrors()->assertSet('confirmingReturn', false);
        $correction = $sale->corrections()->sole();
        $this->assertSame('return', $correction->type);
        $this->assertSame(2000, $correction->refund_total);
        $this->assertSame(19, $this->product->refresh()->stock_on_hand);
        $show->assertSet('reason', '')->assertSet("quantities.{$line->id}", '');

        // Only one left to return now.
        $show->set("quantities.{$line->id}", '2')->set('reason', 'Lagi')->call('returnItems')->assertHasErrors(['items']);
        $this->assertSame(1, $sale->corrections()->count());
    }

    public function test_the_return_preview_uses_the_same_half_up_refund_as_the_correction(): void
    {
        $product = Product::factory()->create();
        $product->baseUnit()->update(['sell_price' => 1001]);
        StockMovement::record($product, 5, 'adjustment', $this->owner, 'Stok awal');
        $sale = $this->sell($this->kasir, [[$product->baseUnit()->refresh(), 3, ['type' => 'nominal', 'value' => 1000]]]); // net 2003 over 3
        $line = $sale->items->first();

        $show = Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])
            ->set('reason', 'Rusak')->set("quantities.{$line->id}", '1')->call('returnItems')
            ->assertSee(rupiah(668)); // 2003 / 3 = 667.67, half-up 668
        $show->call('performReturn');
        $this->assertSame(668, $sale->corrections()->sole()->refund_total);
    }

    public function test_the_void_and_return_entry_buttons_are_secondary_and_the_danger_button_is_in_the_sheet(): void
    {
        $sale = $this->sale();

        $html = Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])->html();
        $this->assertStringNotContainsString('bg-danger', $html);
        $this->assertStringNotContainsString('bg-primary', $html);
        $this->assertStringNotContainsString('tk-btn--danger', $html);
        $this->assertStringNotContainsString('tk-btn--primary', $html);

        $html = Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])
            ->set('reason', 'Rusak')->set('quantities.'.$sale->items->first()->id, '1')->call('returnItems')->html();
        $this->assertStringContainsString('tk-btn--danger', $html);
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

    private function voidedAndReturned(): array
    {
        $kept = $this->sale(); // 3000
        $returned = $this->sale(); // 3000, one back
        $voided = $this->sale();
        $qris = $this->sell($this->kasir, [[$this->product->baseUnit()->refresh(), 2]], ['payment' => ['method' => 'qris', 'confirmed' => true]]);
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);
        app(CorrectSale::class)->void($voided, 'Salah input', $this->owner);

        return compact('kept', 'returned', 'voided', 'qris');
    }

    public function test_the_summary_counts_sales_not_voided_and_omzet_net_of_returns_without_tax(): void
    {
        ShopSetting::current()->update(['tax_enabled' => true, 'tax_rate_bp' => 1100]);
        $this->voidedAndReturned(); // net 3000 + 2000 + 2000

        $this->close(now('Asia/Jakarta')->toDateString()); // per payment method only for locked days (CLOSE-2)

        $list = Livewire::actingAs($this->owner)->test(Index::class)
            ->assertViewHas('summary', ['count' => 3, 'omzet' => 7000]);
        $list->set('method', 'qris')->assertViewHas('summary', ['count' => 1, 'omzet' => 2000]);
        $list->set('method', 'tunai')->assertViewHas('summary', ['count' => 2, 'omzet' => 5000]);
        $list->set('method', 'transfer')->assertViewHas('summary', ['count' => 3, 'omzet' => 7000]); // any other value is ignored
        $list->set('cashier', $this->owner->id)->assertViewHas('summary', ['count' => 0, 'omzet' => 0]);
    }

    private function close(string $date): DayClosing
    {
        return app(CloseDay::class)->handle(CarbonImmutable::parse($date), 0, 0, null, $this->owner);
    }

    /** CLOSE-2: float + Tunai omzet is the expected cash, and all omzet - QRIS omzet is Tunai omzet. */
    public function test_the_summary_hides_the_omzet_of_one_payment_method_until_every_day_in_the_range_is_locked(): void
    {
        $sellDay = function (string $date): void {
            $this->travelTo(CarbonImmutable::parse("$date 10:00", 'Asia/Jakarta'));
            foreach ([['tunai', 1], ['tunai', 3], ['qris', 2], ['qris', 4]] as [$method, $quantity]) {
                $payment = $method === 'qris' ? ['payment' => ['method' => 'qris', 'confirmed' => true]] : [];
                $this->sell($this->kasir, [[$this->product->baseUnit()->refresh(), $quantity]], $payment);
            }
        };
        StockMovement::record($this->product, 100, 'adjustment', $this->owner, 'Stok awal');
        $this->product->baseUnit()->update(['sell_price' => 1234]);
        $sellDay('2026-12-12');
        $this->close('2026-12-12');
        $sellDay('2026-12-13');
        $note = 'Omzet per cara bayar tampil setelah tutup kasir.';
        $hidden = fn ($list, int $count, int $omzet) => $list->assertViewHas('summary', ['count' => $count, 'omzet' => null])
            ->assertSee($note)->assertDontSee(rupiah($omzet))->assertSee(angka($count).' transaksi');
        $shown = fn ($list, int $count, int $omzet) => $list->assertViewHas('summary', ['count' => $count, 'omzet' => $omzet])
            ->assertDontSee($note)->assertSee(rupiah($omzet));

        $list = Livewire::actingAs($this->owner)->test(Index::class); // today, open
        $shown($list, 4, 10 * 1234);
        $hidden($list->set('method', 'tunai'), 2, 4 * 1234);
        $hidden($list->set('method', 'qris'), 2, 6 * 1234);

        $shown($list->set('from', '2026-12-12')->set('to', '2026-12-12'), 2, 6 * 1234); // a locked past day
        $shown($list->set('method', 'tunai'), 2, 4 * 1234);
        $hidden($list->set('to', '2026-12-13'), 4, 8 * 1234); // the locked day and today
        $hidden($list->set('from', '')->set('to', '2026-12-12'), 2, 4 * 1234); // an open start
        $hidden($list->set('from', '2026-12-12')->set('to', ''), 4, 8 * 1234); // an open end

        $closing = $this->close('2026-12-13');
        $shown($list->set('to', '2026-12-13'), 4, 8 * 1234); // both days locked
        app(ReopenDay::class)->handle($closing, 'Salah hitung', $this->owner);
        $hidden($list->set('from', '2026-12-13'), 2, 4 * 1234); // reopened counts as open
        $shown($list->set('method', 'transfer'), 4, 10 * 1234); // no real method, no split
    }

    /** A holiday (no sale, no closing) must not hide the range for ever; a day with any sale of any method does until it is closed. */
    public function test_a_day_without_sales_does_not_hide_the_omzet_of_one_payment_method_but_an_unclosed_selling_day_does(): void
    {
        $sellOn = function (string $date, int $quantity, string $method = 'tunai'): Sale {
            $this->travelTo(CarbonImmutable::parse("$date 23:30", 'Asia/Jakarta'));
            $payment = $method === 'qris' ? ['payment' => ['method' => 'qris', 'confirmed' => true]] : [];

            return $this->sell($this->kasir, [[$this->product->baseUnit()->refresh(), $quantity]], $payment);
        };
        $sellOn('2026-12-07', 1);
        $this->close('2026-12-07');
        $sellOn('2026-12-09', 2); // the 8th is a holiday
        $this->close('2026-12-09');
        $summary = fn (string $from, string $to, $cashier = '') => Livewire::actingAs($this->owner)->test(Index::class)
            ->set('method', 'tunai')->set('cashier', $cashier)->set('from', $from)->set('to', $to)->viewData('summary');

        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00', 'Asia/Jakarta'));
        $this->assertSame(['count' => 2, 'omzet' => 3000], $summary('2026-12-07', '2026-12-13'));
        $this->assertSame(['count' => 2, 'omzet' => null], $summary('2026-12-07', '2026-12-14')); // today, still without a sale

        $qris = $sellOn('2026-12-10', 1, 'qris');
        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00', 'Asia/Jakarta'));
        $this->assertSame(['count' => 2, 'omzet' => null], $summary('2026-12-07', '2026-12-13'));
        $this->assertSame(['count' => 0, 'omzet' => null], $summary('2026-12-07', '2026-12-13', $this->owner->id)); // another cashier's sale blocks too
        app(CorrectSale::class)->void($qris, 'Salah input', $this->owner);
        $this->assertSame(['count' => 2, 'omzet' => null], $summary('2026-12-07', '2026-12-13')); // a voided sale is still a selling day
        $this->close('2026-12-10');
        $this->assertSame(['count' => 2, 'omzet' => 3000], $summary('2026-12-07', '2026-12-13'));

        // 00.30 WIB on the 11th is 17.30 on the 10th in UTC: it is the 11th that waits, and the closed 10th does not cover it.
        $this->travelTo(CarbonImmutable::parse('2026-12-11 00:30', 'Asia/Jakarta'));
        $this->sell($this->kasir, [[$this->product->baseUnit()->refresh(), 4]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00', 'Asia/Jakarta'));
        $this->assertSame(['count' => 2, 'omzet' => 3000], $summary('2026-12-07', '2026-12-10')); // the day before the border
        $this->assertSame(['count' => 1, 'omzet' => null], $summary('2026-12-11', '2026-12-11')); // the day after it
        $this->close('2026-12-11');
        $this->assertSame(['count' => 1, 'omzet' => 4000], $summary('2026-12-11', '2026-12-11'));
    }

    public function test_list_filters_by_payment_and_shows_what_is_left_of_a_returned_sale(): void
    {
        ['kept' => $kept, 'returned' => $returned, 'qris' => $qris] = $this->voidedAndReturned();

        $list = Livewire::actingAs($this->owner)->test(Index::class)
            ->assertSee(rupiah(2000)) // returned: 3000 - 1000
            ->set('method', 'qris')->assertSee($qris->number)->assertDontSee($kept->number)->assertDontSee($returned->number)
            ->assertSee(route('exports.sales', ['from' => now('Asia/Jakarta')->toDateString(), 'to' => now('Asia/Jakarta')->toDateString(), 'cashier' => '', 'method' => 'qris']));
        $list->set('method', 'tunai')->assertSee($kept->number)->assertDontSee($qris->number);
    }

    public function test_detail_totals_what_is_left_and_says_why_a_returned_sale_cannot_be_voided(): void
    {
        ['kept' => $kept, 'returned' => $returned, 'voided' => $voided] = $this->voidedAndReturned();
        $reason = 'Tidak bisa dibatalkan seluruhnya karena sudah ada retur.';

        Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $kept])
            ->assertViewHas('refunded', 0)->assertSeeHtml('wire:click="confirmVoid"')->assertDontSee($reason);
        Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $returned])
            ->assertViewHas('refunded', 1000)->assertSee('Total sekarang')->assertSee(rupiah(2000))
            ->assertDontSeeHtml('wire:click="confirmVoid"')->assertSee($reason);
        Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $voided])
            ->assertViewHas('refunded', 3000)->assertSee(rupiah(0))->assertDontSeeHtml('wire:submit="returnItems"')->assertDontSee($reason);
    }

    public function test_detail_counts_what_was_already_returned_on_each_line(): void
    {
        $sale = $this->sale(quantity: 4);
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        Livewire::actingAs($this->owner)->test(Show::class, ['sale' => $sale])
            ->assertSee('1 diretur')->assertSee('maksimal 3')->assertDontSee('maksimal 4')
            ->assertSeeHtml('data-max="3"');
    }

    public function test_the_list_runs_the_same_number_of_queries_for_more_sales(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($this->owner)->test(Index::class)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->sale();
        $one = $queries();

        $returned = $this->sale();
        $this->sale();
        app(CorrectSale::class)->return($returned, [['sale_item_id' => $returned->items->first()->id, 'quantity' => 1]], 'Rusak', $this->owner);

        $this->assertSame($one, $queries());
    }

    private function soldAt(Sale $sale, string $utc): void
    {
        DB::statement('ALTER TABLE sales DISABLE TRIGGER USER');
        DB::table('sales')->where('id', $sale->id)->update(['sold_at' => $utc.'+00']);
        DB::statement('ALTER TABLE sales ENABLE TRIGGER USER');
    }

    public function test_table_cells_at_desktop_match_the_headers(): void
    {
        $this->sale();
        $html = Livewire::actingAs($this->owner)->test(Index::class)->html();
        $headers = substr_count(explode('</thead>', $html)[0], '<th ');
        $row = explode('</tr>', explode('<tbody', $html)[1])[0];
        preg_match_all('/<td\b([^>]*)>/', $row, $cells);
        $visible = array_filter($cells[1], fn ($attrs) => ! str_contains($attrs, 'lg:hidden'));

        $this->assertSame($headers, count($visible));
    }

    public function test_an_empty_or_unreadable_date_leaves_that_end_open(): void
    {
        $sale = $this->sale();
        $this->soldAt($sale, '2020-01-05 03:00:00');

        Livewire::actingAs($this->owner)->test(Index::class)
            ->set('from', '')->assertOk()->assertSee($sale->number)
            ->set('from', 'garbage')->assertOk()->assertSee($sale->number)
            ->set('to', 'garbage')->assertOk();
    }

    public function test_a_date_postgresql_does_not_know_does_not_break_the_list(): void
    {
        $this->sale($this->kasir);

        $list = fn (string $from, string $to) => Livewire::actingAs($this->owner)->test(Index::class)
            ->set('from', $from)->set('to', $to)->set('method', 'tunai')->viewData('sales')->total();

        // Year 0 leaves the end open; the oldest and the latest dates are real ones.
        $this->assertSame([1, 1, 1, 0], [$list('0000-01-01', ''), $list('', '0000-01-01'), $list('0001-01-01', '9999-12-31'), $list('', '0001-01-01')]);
        $this->actingAs($this->owner)->get('/sales?from=0000-01-01')->assertOk();
    }

    public function test_day_boundaries_follow_the_shop_time_zone(): void
    {
        $late = $this->sale();
        $early = $this->sale();
        // Asia/Jakarta is UTC+7: 16:30 UTC is 23:30 on the 10th, 17:30 UTC is 00:30 on the 11th.
        $this->soldAt($late, '2026-03-10 16:30:00');
        $this->soldAt($early, '2026-03-10 17:30:00');

        Livewire::actingAs($this->owner)->test(Index::class)
            ->set('from', '2026-03-10')->set('to', '2026-03-10')
            ->assertSee($late->number)->assertDontSee($early->number)
            ->set('from', '2026-03-11')->set('to', '2026-03-11')
            ->assertSee($early->number)->assertDontSee($late->number);
    }

    public function test_day_boundaries_use_the_shop_zone_not_the_app_zone(): void
    {
        ShopSetting::current()->update(['time_zone' => 'Asia/Makassar']); // UTC+8, the app runs on Asia/Jakarta
        $sale = $this->sale();
        $this->soldAt($sale, '2026-03-10 16:30:00'); // 00:30 on the 11th in Makassar, 23:30 on the 10th in Jakarta

        Livewire::actingAs($this->owner)->test(Index::class)
            ->set('from', '2026-03-11')->set('to', '2026-03-11')->assertSee($sale->number)
            ->set('from', '2026-03-10')->set('to', '2026-03-10')->assertDontSee($sale->number);
    }
}
