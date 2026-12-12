<?php

namespace Tests\Concurrency;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * SELL-4, SELL-5 under real concurrency: separate PHP processes check out at the same moment. They must see
 * committed rows, so this test cannot use RefreshDatabase's wrapping transaction. It migrates fresh before
 * and after itself (the sales tables refuse TRUNCATE) and leaves an empty migrated schema, so RefreshDatabase
 * tests that run after it still work.
 */
class CheckoutConcurrencyTest extends TestCase
{
    private const WORKERS = 10;

    private const GATE = 1010; // advisory lock id the workers wait on

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        // The workers write committed rows: never point them at the dev database.
        $this->assertSame('takar_test', DB::connection()->getDatabaseName());
        Artisan::call('migrate:fresh');
        $this->beforeApplicationDestroyed(fn () => Artisan::call('migrate:fresh'));

        $this->kasir = User::factory()->kasir()->create();
    }

    public function test_ten_checkouts_for_the_last_unit_make_one_sale(): void
    {
        $unit = $this->unitWithStock(1);

        $outcomes = $this->race(array_map(fn () => $this->request($unit), range(1, self::WORKERS)));

        $this->assertSame(1, $this->outcomesWith($outcomes, 'created'));
        $this->assertSame(array_fill(0, self::WORKERS - 1, 'stock'),
            array_column(array_filter($outcomes, fn ($o) => $o['status'] === 'rejected'), 'reason'));
        $this->assertSame(1, Sale::count());
        $this->assertSame(0, $unit->product->refresh()->stock_on_hand);
        $this->assertSame(0, Product::where('stock_on_hand', '<', 0)->count());
        $this->assertLedgerMatches($unit->product);
    }

    public function test_ten_retries_of_one_key_make_one_sale(): void
    {
        $unit = $this->unitWithStock(10);

        $outcomes = $this->race(array_fill(0, self::WORKERS, $this->request($unit)));

        $this->assertSame(1, $this->outcomesWith($outcomes, 'created'));
        $this->assertSame(self::WORKERS - 1, $this->outcomesWith($outcomes, 'replayed'));
        $this->assertCount(1, array_unique(array_column($outcomes, 'sale_id')));
        $this->assertSame(1, Sale::count());
        $this->assertSame(9, $unit->product->refresh()->stock_on_hand);
        $this->assertLedgerMatches($unit->product);
    }

    private function unitWithStock(int $stock): ProductUnit
    {
        $product = Product::factory()->create();
        StockMovement::record($product, $stock, 'adjustment', User::factory()->owner()->create(), 'Stok awal');

        return $product->baseUnit();
    }

    /** @return array<string, mixed> */
    private function request(ProductUnit $unit): array
    {
        return [
            'checkout_key' => (string) Str::uuid(),
            'lines' => [['product_unit_id' => $unit->id, 'quantity' => 1]],
            'payment' => ['method' => 'tunai', 'paid' => $unit->sell_price],
            'client_total' => $unit->sell_price,
        ];
    }

    /**
     * Starts one worker per request. The workers queue on an advisory lock this test holds; once all are
     * waiting, it lets go and they check out together.
     *
     * @param  list<array<string, mixed>>  $requests
     * @return list<array<string, mixed>>
     */
    private function race(array $requests): array
    {
        DB::select('SELECT pg_advisory_lock(?)', [self::GATE]);

        $pool = Process::pool(function (Pool $pool) use ($requests) {
            foreach ($requests as $request) {
                $pool->path(base_path())
                    ->env(['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'takar_test', 'DB_URL' => ''])
                    ->input(json_encode($request))
                    ->timeout(120)
                    ->command([PHP_BINARY, 'tests/Concurrency/checkout_worker.php', (string) self::GATE, (string) $this->kasir->id]);
            }
        })->start();

        $deadline = time() + 60;
        while ($this->waitingAtGate() < count($requests)) {
            $this->assertSame(count($requests), $pool->running()->count(), 'A worker stopped before the gate.');
            $this->assertLessThan($deadline, time(), 'The workers did not reach the gate.');
            usleep(50_000);
        }
        DB::select('SELECT pg_advisory_unlock(?)', [self::GATE]);

        return $pool->wait()->collect()->map(function ($result) {
            $this->assertTrue($result->successful(), $result->errorOutput().$result->output());

            return json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
        })->values()->all();
    }

    private function waitingAtGate(): int
    {
        return DB::table('pg_locks')->where('locktype', 'advisory')->where('objid', self::GATE)->where('granted', false)->count();
    }

    private function outcomesWith(array $outcomes, string $status): int
    {
        return count(array_filter($outcomes, fn ($o) => $o['status'] === $status));
    }

    private function assertLedgerMatches(Product $product): void
    {
        $this->assertSame($product->refresh()->stock_on_hand, (int) $product->stockMovements()->sum('quantity'));
    }
}
