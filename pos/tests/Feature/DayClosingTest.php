<?php

namespace Tests\Feature;

use App\Actions\CloseDay;
use App\Actions\CorrectSale;
use App\Actions\ReopenDay;
use App\Livewire\DayClosing as DayClosingScreen;
use App\Models\DayClosing;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\ClosingDays;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** CLOSE-1..CLOSE-5, RPT-3, plan D23: the blind day closing with QRIS reconciliation. */
class DayClosingTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private User $owner;

    private User $kasir;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->kasir = User::factory()->kasir()->create();
        $this->product = Product::factory()->create();
        $this->product->baseUnit()->update(['sell_price' => 1000]);
        StockMovement::record($this->product, 500, 'adjustment', $this->owner, 'Stok awal');
        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));
    }

    private function sale(int $quantity, string $method = 'tunai'): Sale
    {
        $payment = $method === 'qris' ? ['payment' => ['method' => 'qris', 'confirmed' => true]] : [];

        return $this->sell($this->kasir, [[$this->product->baseUnit()->refresh(), $quantity]], $payment);
    }

    private function close(int $openingFloat, int $countedCash, ?User $by = null, string $date = '2026-12-13'): DayClosing
    {
        return app(CloseDay::class)->handle(CarbonImmutable::parse($date), $openingFloat, $countedCash, null, $by ?? $this->kasir);
    }

    private function returnOne(Sale $sale, int $quantity): void
    {
        app(CorrectSale::class)->return($sale, [['sale_item_id' => $sale->items->first()->id, 'quantity' => $quantity]], 'Rusak', $this->owner);
    }

    public function test_expected_cash_is_float_plus_tunai_minus_refunds_and_qris_nets_neither_voids_nor_returns(): void
    {
        $this->sale(3);                                  // Tunai 3.000
        app(CorrectSale::class)->void($this->sale(2), 'Salah input', $this->owner); // Tunai 2.000, refund 2.000: nets to zero
        $this->returnOne($this->sale(5), 1);             // Tunai 5.000, refund 1.000
        $this->sale(4, 'qris');                          // QRIS 4.000
        $this->returnOne($this->sale(6, 'qris'), 2);     // QRIS 6.000, refund 2.000 in cash, not netted from QRIS
        app(CorrectSale::class)->void($this->sale(7, 'qris'), 'Salah input', $this->owner); // QRIS 7.000 voided: still in QRIS, refund 7.000 in cash

        $closing = $this->close(50000, 47000);

        // 50.000 + (3.000 + 2.000 + 5.000) - (2.000 + 1.000 + 2.000 + 7.000)
        $this->assertSame(48000, $closing->expected_cash);
        $this->assertSame(48000, $closing->expectedCash());
        $this->assertSame(-1000, $closing->cash_variance);
        $this->assertSame(17000, $closing->qris_pos_total);
        $this->assertNull($closing->qris_difference);
        $this->assertSame($this->kasir->id, $closing->counted_by);
        $this->assertSame(['sales' => 4, 'tunai' => 10000, 'qris' => 17000, 'refunds' => 12000, 'omzet' => 27000 - 12000], $closing->totals());
    }

    public function test_a_voided_qris_sale_and_a_qris_return_do_not_change_the_qris_pos_total(): void
    {
        $returned = $this->sale(6, 'qris');
        $this->sale(4, 'qris');
        $this->returnOne($returned, 3);
        app(CorrectSale::class)->void($this->sale(9, 'qris'), 'Salah input', $this->owner);

        $closing = $this->close(0, 0);
        $this->assertSame(19000, $closing->qris_pos_total); // refunds are drawer cash, already out of the expected cash

        $closing->recordMerchantQris(18500, $this->owner);
        $this->assertSame(-500, $closing->refresh()->qris_difference); // merchant - POS, may be negative
        $closing->recordMerchantQris(19200, $this->owner);
        $this->assertSame(200, $closing->refresh()->qris_difference);
        $this->assertSame($this->owner->id, $closing->qris_recorded_by);
        $this->assertNotNull($closing->qris_recorded_at);
    }

    public function test_the_result_shows_the_figures_at_close_even_after_later_sales_and_returns(): void
    {
        ShopSetting::current()->update(['owner_whatsapp' => '6281234567890']);
        $first = $this->sale(3);
        $this->sale(4, 'qris');
        $closing = $this->close(10000, 13000);

        $this->travel(5)->minutes();
        $this->sale(2);              // Tunai after the close
        $this->returnOne($first, 1); // refund after the close
        $this->sale(1, 'qris');

        $atClose = ['sales' => 2, 'tunai' => 3000, 'qris' => 4000, 'refunds' => 0, 'omzet' => 7000];
        $this->assertSame($atClose, $closing->refresh()->totals());
        $this->assertSame($closing->expected_cash, $closing->expectedCash());

        $html = $this->actingAs($this->owner)->get('/closing?business_date=2026-12-13')->assertOk()
            ->assertSee(rupiah(13000))->assertSee(__('Balanced'))->assertDontSee(rupiah(5000))->assertDontSee('−'.rupiah(1000))
            ->getContent();
        $this->assertSame(1, preg_match('/data-wa-closing="([^"]+)"/', $html, $match));
        $summary = json_decode(html_entity_decode($match[1]), true);
        $this->assertSame([3000, 7000, 4000, 0], [$summary['tunai'], $summary['omzet'], $summary['qris_pos_total'], $summary['cash_variance']]);
        // They add up: float + cash sales - refunds = expected cash.
        $this->assertSame($closing->expected_cash, $closing->opening_float + $atClose['tunai'] - $atClose['refunds']);
    }

    public function test_a_stale_screen_or_model_gets_a_refusal_not_a_server_error_after_someone_else_reopens(): void
    {
        $stale = $this->close(0, 0);
        $screen = Livewire::actingAs($this->owner)->test(DayClosingScreen::class)->set('business_date', '2026-12-13');
        $reopenScreen = Livewire::actingAs($this->owner)->test(DayClosingScreen::class)->set('business_date', '2026-12-13')->call('confirmReopen');

        $this->actingAs($this->owner);
        app(ReopenDay::class)->handle(DayClosing::find($stale->id), 'Salah hitung', $this->owner);

        $screen->set('qris_merchant_total', '100')->call('saveMerchantQris')->assertHasErrors(['business_date'])->assertSee('Tutup kasir ini sudah dibuka kembali.');
        $reopenScreen->set('reopen_reason', 'Lagi')->call('reopen')->assertHasErrors(['business_date'])->assertSee('Tutup kasir ini sudah dibuka kembali.');

        foreach ([fn () => $stale->recordMerchantQris(100, $this->owner), fn () => app(ReopenDay::class)->handle($stale, 'Lagi', $this->owner)] as $write) {
            try {
                $write();
                $this->fail('A write on a reopened closing was accepted.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('dibuka kembali', implode(' ', array_merge(...array_values($e->errors()))));
            }
        }
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'like', 'day_closing.%')->count());
    }

    public function test_the_business_date_follows_the_shop_zone_at_both_midnights(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 23:30', 'Asia/Jakarta'));
        $yesterday = $this->sale(1);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 00:30', 'Asia/Jakarta'));
        $this->sale(2);
        $this->returnOne($yesterday, 1); // made today: today's refund, though the sale was yesterday
        $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30', 'Asia/Jakarta'));
        $this->sale(4);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:30', 'Asia/Jakarta'));
        $this->sale(8);

        $this->assertSame(10000 + 2000 + 4000 - 1000, $this->close(10000, 0, $this->owner)->expected_cash);
        $this->assertSame(10000 + 1000, $this->close(10000, 0, $this->owner, '2026-12-12')->expected_cash);
    }

    public function test_the_shop_zone_wins_over_the_app_zone(): void
    {
        ShopSetting::current()->update(['time_zone' => 'Asia/Makassar']); // app zone stays Asia/Jakarta
        $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30', 'Asia/Makassar')); // 22.30 WIB, same day
        $this->sale(3);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:30', 'Asia/Makassar')); // 23.30 WIB on the 13th, but the 14th in the shop
        $this->sale(5);

        $this->assertSame(3000, $this->close(0, 0, $this->owner)->expected_cash);
        $this->assertSame(5000, $this->close(0, 0, $this->owner, '2026-12-14')->expected_cash);
    }

    public function test_the_page_is_blind_before_the_count_is_submitted(): void
    {
        ShopSetting::current()->update(['default_opening_float' => 50000]);
        $this->product->baseUnit()->update(['sell_price' => 1237]);
        $this->sale(3);          // Tunai 3.711, expected 53.711
        $this->sale(2, 'qris');  // QRIS 2.474

        $html = $this->actingAs($this->kasir)->get('/closing')->assertOk()->getContent();

        foreach (['3.711', '53.711', '2.474', '6.185'] as $figure) {
            $this->assertStringNotContainsString($figure, $html);
        }
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $html, $match));
        $snapshot = json_decode(html_entity_decode($match[1]), true);
        $this->assertEqualsCanonicalizing(
            ['business_date', 'opening_float', 'counted_cash', 'note', 'qris_merchant_total', 'confirming', 'reopening', 'reopen_reason'],
            array_keys($snapshot['data']),
        );
        $this->assertSame(50000, $snapshot['data']['opening_float']); // prefilled from settings
        $this->assertStringNotContainsString('3711', json_encode($snapshot));

        // After the count is locked the result is shown.
        Livewire::actingAs($this->kasir)->test(DayClosingScreen::class)
            ->assertDontSee('53.711')
            ->set('counted_cash', '53000')->call('confirm')->assertSet('confirming', true)->assertDontSee('53.711')
            ->call('close')->assertHasNoErrors()
            ->assertSee(rupiah(53711))->assertSee(rupiah(53000))->assertSeeInOrder(['Uang kurang', rupiah(711)])
            ->assertSee(rupiah(3711))->assertSee(rupiah(2474));
    }

    /** D6, CLOSE-2: 10 Dec stays open, 11 Dec is locked, 12 Dec is reopened, today (13 Dec) is open. Every open day holds its own odd figures. */
    private function sellFourDays(): void
    {
        $this->product->baseUnit()->update(['sell_price' => 123457]);
        foreach (['2026-12-10' => 3, '2026-12-11' => 5, '2026-12-12' => 7, '2026-12-13' => 11] as $date => $quantity) {
            $this->travelTo(CarbonImmutable::parse("$date 10:00", 'Asia/Jakarta'));
            $this->sale($quantity);
            $this->returnOne($this->sale(2), 1);
            app(CorrectSale::class)->void($this->sale(4), 'Salah input', $this->owner);
            $this->travelTo(CarbonImmutable::parse("$date 21:10", 'Asia/Jakarta'));
            if ($date === '2026-12-11') {
                $this->close(1000, 1000 + 6 * 123457 - 500, date: $date);
            }
            if ($date === '2026-12-12') {
                app(ReopenDay::class)->handle($this->close(1000, 777777, date: $date), 'Salah hitung', $this->owner);
            }
        }
    }

    /** Net omzet, Tunai, refunds and expected cash of the open days, as digits; the reopened count too. */
    private const OPEN_FIGURES = [4 * 123457, 9 * 123457, 5 * 123457, 1000 + 4 * 123457, 8 * 123457, 13 * 123457, 1000 + 8 * 123457, 12 * 123457, 17 * 123457, 1000 + 12 * 123457, 777777];

    private function assertHoldsNoOpenFigure(string $html): void
    {
        foreach (self::OPEN_FIGURES as $figure) {
            $this->assertStringNotContainsString(angka($figure), $html);
            $this->assertStringNotContainsString((string) $figure, $html); // also the Livewire snapshot
        }
    }

    public function test_the_seven_day_list_holds_figures_of_locked_days_only(): void
    {
        $this->sellFourDays();

        $days = collect(ClosingDays::lastSevenDays());
        $this->assertSame(['2026-12-13', '2026-12-12', '2026-12-11', '2026-12-10', '2026-12-09', '2026-12-08', '2026-12-07'], $days->map(fn ($day) => $day['date']->toDateString())->all());
        $this->assertSame(['2026-12-11'], $days->whereNotNull('closing')->map(fn ($day) => $day['date']->toDateString())->values()->all());
        $this->assertSame([2, 6 * 123457], [$days[2]['totals']['sales'], $days[2]['totals']['omzet']]); // the void is out, the return is netted
        $this->assertSame([null], $days->except(2)->pluck('totals')->unique()->values()->all());

        $html = $this->actingAs($this->owner)->get('/closing')->assertOk()
            ->assertSeeInOrder(['Minggu 13 Des', 'Belum ditutup', 'Sabtu 12 Des', 'Belum ditutup', 'Jumat 11 Des', $this->kasir->name.' · 21.10', rupiah(6 * 123457), 'Kurang '.rupiah(500), 'Kamis 10 Des', 'Belum ditutup'])
            ->getContent();
        $this->assertHoldsNoOpenFigure($html);

        // An open day's row has a dash for omzet, transactions and difference: no number at all but its date.
        $this->assertSame(6, preg_match_all('#<tr wire:key="day-(?!2026-12-11)[^"]+".*?</tr>#s', $html, $rows));
        foreach ($rows[0] as $row) {
            $text = preg_replace('/\s+/', ' ', strip_tags($row));
            $this->assertSame(3, substr_count($text, '—'), $text);
            $this->assertSame(1, preg_match_all('/\d+/', $text), $text);
        }
    }

    public function test_the_count_step_of_any_open_day_is_blind_for_both_roles(): void
    {
        $this->sellFourDays();

        foreach (['2026-12-10', '2026-12-12', '2026-12-13'] as $date) {
            $html = $this->actingAs($this->owner)->get("/closing?business_date=$date")->assertOk()->assertSee('Kunci hitungan')->getContent();
            $this->assertHoldsNoOpenFigure($html);
        }

        // A Kasir always counts today: no list, and no other day through the address.
        foreach (['/closing', '/closing?business_date=2026-12-11'] as $url) {
            $html = $this->actingAs($this->kasir)->get($url)->assertOk()
                ->assertSee('Minggu, 13 Desember 2026')->assertSee('Kunci hitungan')->assertDontSee('7 hari terakhir')->assertDontSee('2026-12-11')->getContent();
            $this->assertHoldsNoOpenFigure($html);
            $this->assertStringNotContainsString(angka(6 * 123457), $html);
        }
    }

    public function test_the_owner_opens_a_day_from_the_list_and_goes_back(): void
    {
        $this->close(0, 0);

        $this->actingAs($this->owner)->get('/closing')
            ->assertSee('7 hari terakhir')->assertDontSee('Kunci hitungan')
            ->assertSee('href="'.route('closing', ['business_date' => '2026-12-13']).'"', false)
            ->assertSee('href="'.route('closing', ['business_date' => '2026-12-12']).'"', false);
        $this->get('/closing?business_date=2026-12-13')->assertSee('Dikunci oleh')->assertSee('href="'.route('closing').'"', false)->assertDontSee('7 hari terakhir');
        $this->get('/closing?business_date=2026-12-01')->assertSee('Selasa, 1 Desember 2026')->assertSee('Kunci hitungan'); // older than the list
    }

    public function test_an_impossible_or_future_date_in_the_address_falls_back_to_today(): void
    {
        $answers = [];
        foreach (['abc', '2026-12-14', '2026-02-30', '0000-01-01'] as $date) {
            $response = $this->actingAs($this->owner)->get("/closing?business_date=$date");
            $answers[$date] = [$response->status(), str_contains($response->getContent(), 'Minggu, 13 Desember 2026'), str_contains($response->getContent(), 'Kunci hitungan')];
        }

        $this->assertSame(array_fill_keys(array_keys($answers), [200, true, true]), $answers);
    }

    public function test_the_list_warns_about_an_unclosed_yesterday(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Asia/Jakarta'));
        $this->sale(1);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));

        $this->actingAs($this->owner)->get('/closing')->assertSee('Sabtu 12 Des belum ditutup.');
        $this->close(0, 0, $this->owner, '2026-12-12');
        $this->get('/closing')->assertDontSee('belum ditutup.');
    }

    public function test_the_count_is_validated_and_confirmed_before_it_is_locked(): void
    {
        Livewire::actingAs($this->kasir)->test(DayClosingScreen::class)
            ->call('confirm')->assertHasErrors(['counted_cash'])->assertSet('confirming', false)
            ->set('counted_cash', '-5')->call('confirm')->assertHasErrors(['counted_cash'])
            ->set('counted_cash', '1000')->set('qris_merchant_total', '2500')->call('confirm')->assertSet('confirming', true)
            ->call('cancel')->assertSet('confirming', false);

        $this->assertSame(0, DayClosing::count());

        Livewire::actingAs($this->kasir)->test(DayClosingScreen::class)
            ->set('opening_float', '1000')->set('counted_cash', '1000')->set('note', 'Uang receh kurang')->set('qris_merchant_total', '2500')
            ->call('confirm')->call('close')->assertSee('Cocok');

        $closing = DayClosing::sole();
        $this->assertSame([1000, 'Uang receh kurang', 2500, $this->kasir->id], [$closing->counted_cash, $closing->note, $closing->qris_merchant_total, $closing->qris_recorded_by]);
    }

    public function test_a_submitted_count_cannot_be_changed(): void
    {
        $closing = $this->close(10000, 9000);

        foreach (['counted_cash' => 1, 'expected_cash' => 1, 'opening_float' => 1, 'qris_pos_total' => 1, 'business_date' => '2026-12-01', 'counted_by' => $this->owner->id] as $column => $value) {
            try {
                DB::transaction(fn () => DB::table('day_closings')->where('id', $closing->id)->update([$column => $value]));
                $this->fail("$column was changed.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('cannot change', $e->getMessage());
            }
        }
        $this->expectException(QueryException::class);
        DB::table('day_closings')->where('id', $closing->id)->delete();
    }

    public function test_a_second_closing_for_a_date_is_refused(): void
    {
        $this->close(0, 0);

        try {
            $this->close(0, 500, $this->owner);
            $this->fail('A second closing was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('business_date', $e->errors());
        }
        $this->assertSame(1, DayClosing::count());

        $this->expectException(QueryException::class); // the partial unique index is the last guard
        DB::table('day_closings')->insert(['business_date' => '2026-12-13', 'opening_float' => 0, 'counted_cash' => 0,
            'expected_cash' => 0, 'qris_pos_total' => 0, 'counted_by' => $this->kasir->id, 'closed_at' => now()]);
    }

    public function test_a_kasir_closes_only_today_and_nobody_closes_the_future(): void
    {
        $refused = function (callable $close) {
            try {
                $close();
                $this->fail('The closing was accepted.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('business_date', $e->errors());
            }
        };
        $refused(fn () => $this->close(0, 0, $this->kasir, '2026-12-12'));
        $refused(fn () => $this->close(0, 0, $this->owner, '2026-12-14'));
        $this->assertSame('2026-12-12', $this->close(0, 0, $this->owner, '2026-12-12')->business_date->toDateString());

        // A Kasir who changes the date in the browser still closes today.
        Livewire::actingAs($this->kasir)->test(DayClosingScreen::class)
            ->set('business_date', '2026-12-10')->set('counted_cash', '0')->call('confirm')->call('close')->assertHasNoErrors();
        $this->assertTrue(DayClosing::where('business_date', '2026-12-13')->exists());
        $this->assertFalse(DayClosing::where('business_date', '2026-12-10')->exists());
    }

    public function test_owner_reopen_needs_a_reason_is_audited_and_allows_a_new_count(): void
    {
        $this->sale(3);
        $first = $this->close(10000, 12000);

        try {
            app(ReopenDay::class)->handle($first, '  ', $this->owner);
            $this->fail('A reopen without a reason was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reopen_reason', $e->errors());
        }

        $this->actingAs($this->owner);
        app(ReopenDay::class)->handle($first, 'Salah hitung', $this->owner);
        $first->refresh();
        $this->assertSame(['Salah hitung', $this->owner->id], [$first->reopen_reason, $first->reopened_by]);
        $this->assertNotNull($first->reopened_at);
        $this->assertSame(12000, $first->counted_cash); // kept, never deleted

        $audit = DB::table('audit_entries')->where('action', 'day_closing.reopened')->sole();
        $this->assertSame($first->id, $audit->subject_id);
        $this->assertSame(12000, json_decode($audit->before, true)['counted_cash']);
        $this->assertSame(13000, json_decode($audit->before, true)['expected_cash']);
        $this->assertSame('Salah hitung', json_decode($audit->after, true)['reopen_reason']);

        $second = $this->close(10000, 13000);
        $this->assertSame(0, $second->cash_variance);
        $this->assertSame(2, DayClosing::count());

        $this->expectException(ValidationException::class); // a reopened closing stays reopened
        app(ReopenDay::class)->handle($first, 'Lagi', $this->owner);
    }

    public function test_a_kasir_cannot_reopen_or_change_the_merchant_total_later(): void
    {
        $closing = $this->close(0, 0);

        try {
            app(ReopenDay::class)->handle($closing, 'Salah hitung', $this->kasir);
            $this->fail('A Kasir reopened a closing.');
        } catch (AuthorizationException) {
        }
        try {
            $closing->recordMerchantQris(100, $this->kasir);
            $this->fail('A Kasir changed the merchant total after closing.');
        } catch (AuthorizationException) {
        }
        $this->assertNull($closing->refresh()->reopened_at);
        $this->assertNull($closing->qris_merchant_total);

        foreach (['saveMerchantQris', 'confirmReopen', 'reopen'] as $action) {
            $screen = Livewire::actingAs($this->owner)->test(DayClosingScreen::class);
            $this->actingAs($this->kasir);
            $screen->call($action)->assertForbidden();
        }
    }

    public function test_an_empty_reopen_reason_is_refused_inside_the_open_sheet(): void
    {
        $this->close(0, 0);

        $screen = Livewire::actingAs($this->owner)->test(DayClosingScreen::class)->set('business_date', '2026-12-13')
            ->call('confirmReopen')->call('reopen')
            ->assertHasErrors('reopen_reason')->assertSet('reopening', true)->assertSee('Buka kembali tutup kasir ini?');

        // The refusal belongs to that attempt: a sheet opened again starts clean.
        $screen->call('cancel')->call('confirmReopen')->assertHasNoErrors();
        $screen->set('reopen_reason', 'Salah hitung')->call('reopen')->assertHasNoErrors()->assertSet('reopening', false);
    }

    public function test_the_owner_records_the_merchant_total_later_and_reopens_from_the_screen(): void
    {
        $this->sale(4, 'qris');
        $this->close(0, 0);

        Livewire::actingAs($this->owner)->test(DayClosingScreen::class)->set('business_date', '2026-12-13')
            ->assertSee(rupiah(4000))
            ->set('qris_merchant_total', '3000')->call('saveMerchantQris')->assertHasNoErrors()
            ->assertSee('Kurang '.rupiah(1000))
            ->call('confirmReopen')->assertSet('reopening', true)
            ->call('reopen')->assertHasErrors(['reopen_reason'])
            ->set('reopen_reason', 'Salah hitung')->call('reopen')->assertHasNoErrors()
            ->assertSee(__('Lock the count'));

        $closing = DayClosing::sole();
        $this->assertSame([3000, -1000, $this->owner->id], [$closing->qris_merchant_total, $closing->qris_difference, $closing->qris_recorded_by]);
        $this->assertNotNull($closing->reopened_at);
        $this->assertTrue(DB::table('audit_entries')->where('action', 'day_closing.qris_recorded')->exists());

        // After a reopen the old figures are gone from the page: the next count is blind again.
        $this->assertStringNotContainsString(rupiah(4000), $this->actingAs($this->kasir)->get('/closing')->getContent());
    }

    public function test_the_owner_picks_an_earlier_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Asia/Jakarta'));
        $this->sale(3);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'Asia/Jakarta'));

        Livewire::actingAs($this->owner)->test(DayClosingScreen::class)
            ->assertSet('business_date', '')->assertSee('7 hari terakhir')
            ->set('business_date', '2026-12-12')->set('counted_cash', '3000')->call('confirm')->call('close')
            ->assertHasNoErrors()->assertSee('Cocok');
        $this->assertSame(3000, DayClosing::where('business_date', '2026-12-12')->sole()->expected_cash);
    }

    public function test_switching_the_date_clears_the_typed_count_note_and_merchant_total(): void
    {
        Livewire::actingAs($this->owner)->test(DayClosingScreen::class)
            ->set('counted_cash', '3000')->set('note', 'Selisih')->set('qris_merchant_total', '500')
            ->set('business_date', '2026-12-12')
            ->assertSet('counted_cash', '')->assertSet('note', '')->assertSet('qris_merchant_total', '');
    }

    public function test_the_whatsapp_button_needs_the_owner_number(): void
    {
        $this->close(0, 0);

        $this->actingAs($this->kasir)->get('/closing')
            ->assertDontSee('data-wa-closing', false)->assertSee(__('Add the Owner WhatsApp number in Settings to send the summary.'));

        ShopSetting::current()->update(['owner_whatsapp' => '6281234567890']);
        $this->actingAs($this->kasir)->get('/closing')
            ->assertSee('data-wa-closing', false)->assertSee('6281234567890')->assertSee(__('Send summary to the Owner'));
    }

    public function test_kasir_reaches_the_closing_from_the_till_and_the_owner_from_the_menu(): void
    {
        $this->actingAs($this->kasir)->get('/pos')->assertSee(route('closing'), false);
        $this->actingAs($this->owner)->get('/settings')->assertSee('href="'.route('sales.index').'"', false); // the menu leads to Penjualan
        $this->actingAs($this->owner)->get('/sales')->assertSee(route('closing'), false); // the Tutup kasir tab of Penjualan
    }
}
