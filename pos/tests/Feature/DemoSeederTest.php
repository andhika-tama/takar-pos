<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\DayClosing;
use App\Models\Device;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\Sale;
use App\Models\StockGap;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** DEMO-1, DEMO-2: the synthetic warung sembako, seeded small. */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private const SALES = 700;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Asia/Jakarta'));
        config(['takar.demo' => true, 'takar.demo_sales' => self::SALES, 'takar.demo_password' => 'sandi-demo-uji']);
    }

    public function test_it_seeds_a_demo_shop_whose_stock_matches_the_ledger(): void
    {
        $this->artisan('db:seed', ['--class' => DemoSeeder::class])
            ->doesntExpectOutputToContain('sandi-demo-uji') // ACC-4
            ->assertExitCode(0);

        $owner = User::where('username', 'owner')->sole();
        $kasir = User::where('username', 'kasir')->sole();
        $this->assertSame([Role::Owner, Role::Kasir], [$owner->role, $kasir->role]);
        $this->assertTrue(Hash::check('sandi-demo-uji', $owner->password));
        $this->assertTrue(Hash::check('sandi-demo-uji', $kasir->password));

        // History plus the synced tail.
        $history = Sale::whereNull('device_id')->count();
        $this->assertSame(self::SALES, $history);

        // Units on sembako lines; grosir tiers on a few; barcodes on most units.
        $this->assertEqualsCanonicalizing(['pcs', 'renceng', 'dus'], ProductUnit::distinct()->pluck('name')->all());
        $this->assertGreaterThan(0, DB::table('sale_items')->where('unit_factor', '>', 1)->count());
        $tiered = ProductUnit::where('tiers', '!=', '[]')->count();
        $this->assertTrue($tiered >= 2 && $tiered <= 6, "tiers on $tiered units");
        $this->assertGreaterThan(0.8, ProductUnit::whereNotNull('barcode')->count() / ProductUnit::count());

        // One past and one running promo.
        $this->assertSame(1, Promo::where('ends_at', '<=', now())->count());
        $this->assertSame(1, Promo::where('starts_at', '<=', now())->where('ends_at', '>', now())->count());
        $this->assertSame(2, Promo::count());

        // Two devices, each with synced offline sales, and one open stock gap.
        $this->assertSame(2, Device::count());
        foreach (Device::all() as $device) {
            $this->assertGreaterThan(0, Sale::where('device_id', $device->id)->whereNotNull('device_sold_at')->count());
        }
        $this->assertSame(1, StockGap::where('status', 'open')->count());

        // One closed day: yesterday.
        $closing = DayClosing::sole();
        $this->assertSame('2026-12-19', $closing->business_date->toDateString());
        $this->assertSame($closing->expected_cash, $closing->counted_cash);

        $this->assertMoneyAddsUp();
        $this->assertSame(0, DB::table('products')->where('stock_on_hand', '<', 0)->count());
        $this->artisan('stock:verify')->assertExitCode(0);
    }

    public function test_history_shows_weekday_and_lebaran_patterns(): void
    {
        $this->seed(DemoSeeder::class);

        $perDay = fn (string $from, string $to) => Sale::whereNull('device_id')
            ->where('sold_at', '>=', CarbonImmutable::parse($from, 'Asia/Jakarta'))
            ->where('sold_at', '<', CarbonImmutable::parse($to, 'Asia/Jakarta')->addDay())
            ->count() / (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1);

        // The week before Lebaran 2026 (20 March) against two ordinary weeks in May.
        $this->assertGreaterThan(1.4 * $perDay('2026-05-04', '2026-05-17'), $perDay('2026-03-13', '2026-03-19'));
        // Saturdays sell more than Tuesdays.
        $weekday = fn (int $isoDow) => DB::table('sales')->whereNull('device_id')
            ->whereRaw("EXTRACT(ISODOW FROM sold_at AT TIME ZONE 'Asia/Jakarta') = ?", [$isoDow])->count();
        $this->assertGreaterThan($weekday(2), $weekday(6));
    }

    public function test_every_seeding_year_has_one_lebaran_in_the_window(): void
    {
        $seeder = new DemoSeeder;
        $zone = new \ReflectionProperty($seeder, 'zone');
        $zone->setValue($seeder, 'Asia/Jakarta');
        $season = new \ReflectionMethod($seeder, 'season');

        foreach (range(2025, 2035) as $year) {
            $today = CarbonImmutable::parse("$year-06-01", 'Asia/Jakarta');
            $start = $today->subDays(371);

            $inWindow = array_filter(
                DemoSeeder::lebarans(),
                fn (string $d) => ($l = CarbonImmutable::parse($d, 'Asia/Jakarta')) >= $start && $l < $today,
            );
            $this->assertCount(1, $inWindow, "Lebaran dates in the window before 1 June $year");

            $ramadan = false;
            for ($i = 0; $i < 371; $i++) {
                $ramadan = $ramadan || $season->invoke($seeder, $start->addDays($i))[1];
            }
            $this->assertTrue($ramadan, "Ramadan in the window before 1 June $year");
        }
    }

    public function test_it_refuses_a_database_that_has_sales(): void
    {
        $owner = User::factory()->owner()->create();
        $product = Product::factory()->create();
        StockMovement::record($product, 5, 'adjustment', $owner, 'Stok awal');
        $this->sell($owner, [[$product->baseUnit(), 1]]);

        try {
            $this->seed(DemoSeeder::class);
            $this->fail('DemoSeeder ran on a shop with sales.');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, Sale::count());
        $this->assertFalse(User::where('username', 'kasir')->exists());
    }

    public function test_it_refuses_to_run_unless_demo_is_on(): void
    {
        // A fresh real install: an Owner with a password, no products or sales yet.
        config(['takar.demo' => false]);
        $owner = User::factory()->owner()->create(['username' => 'owner', 'password' => 'sandi-pemilik-asli']);
        $shop = DB::table('shop_settings')->first();

        try {
            $this->seed(DemoSeeder::class);
            $this->fail('DemoSeeder ran with TAKAR_DEMO off.');
        } catch (RuntimeException $e) {
            $this->assertSame(__('Set TAKAR_DEMO=true to seed the demo shop.'), $e->getMessage());
        }

        $this->assertTrue(Hash::check('sandi-pemilik-asli', $owner->fresh()->password));
        $this->assertFalse(User::where('username', 'kasir')->exists());
        $this->assertSame(0, Product::count());
        $this->assertEquals($shop, DB::table('shop_settings')->first());
    }

    public function test_the_database_seeder_seeds_the_demo_only_when_demo_is_on(): void
    {
        config(['takar.demo' => false]);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(0, Sale::count());
        $this->assertFalse(User::where('username', 'kasir')->exists());
    }

    public function test_with_demo_on_the_database_seeder_seeds_once(): void
    {
        config(['takar.demo' => true]);
        $this->seed(DatabaseSeeder::class);
        $sales = Sale::count();
        $this->assertGreaterThan(self::SALES, $sales);
        $this->assertSame(1, User::where('role', Role::Owner)->count());

        // Every `docker compose up` seeds again: nothing changes and nothing fails.
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($sales, Sale::count());
    }

    /** Totals of every sale are exact sums of its lines, and the ledger mirrors the lines sold. */
    private function assertMoneyAddsUp(): void
    {
        $bad = DB::select('SELECT s.id FROM sales s JOIN (SELECT sale_id, SUM(unit_price * quantity) AS gross, SUM(item_discount) AS item,
                SUM(transaction_discount_share) AS tx, SUM(net_total) AS net, SUM(tax_share) AS tax FROM sale_items GROUP BY sale_id) i ON i.sale_id = s.id
            JOIN payments p ON p.sale_id = s.id
            WHERE i.gross <> s.gross_total OR i.item <> s.item_discount_total OR i.tx <> s.transaction_discount_amount
                OR i.net <> s.net_total OR i.tax <> s.tax_amount OR s.gross_total - s.item_discount_total - s.transaction_discount_amount <> s.net_total
                OR s.net_total + s.tax_amount <> s.grand_total OR p.change_amount <> p.amount_tendered - s.grand_total');
        $this->assertSame([], $bad);
        $this->assertSame(Sale::count(), DB::table('payments')->count());

        $ledger = DB::select("SELECT p.id FROM products p
            LEFT JOIN (SELECT product_id, SUM(base_quantity) AS sold FROM sale_items GROUP BY product_id) i ON i.product_id = p.id
            LEFT JOIN (SELECT product_id, SUM(quantity) AS moved FROM stock_movements WHERE type = 'sale' GROUP BY product_id) m ON m.product_id = p.id
            WHERE COALESCE(i.sold, 0) <> -COALESCE(m.moved, 0)");
        $this->assertSame([], $ledger);
    }
}
