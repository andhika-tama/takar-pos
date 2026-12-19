<?php

namespace Tests\Concurrency;

use App\Actions\SyncResult;
use App\Models\Device;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\RejectedSync;
use App\Models\Sale;
use App\Models\StockGap;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * OFF-4, OFF-8 under real concurrency: separate PHP processes sync at the same moment (as CheckoutConcurrencyTest).
 * Migrates fresh before and after itself and leaves an empty migrated schema.
 */
class SyncConcurrencyTest extends TestCase
{
    private const WORKERS = 10;

    private const GATE = 1026; // advisory lock id the workers wait on

    private User $kasir;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        // The workers write committed rows: never point them at the dev database.
        $this->assertSame('takar_test', DB::connection()->getDatabaseName());
        Artisan::call('migrate:fresh');
        $this->beforeApplicationDestroyed(fn () => Artisan::call('migrate:fresh'));

        $this->kasir = User::factory()->kasir()->create();
        $this->device = Device::touchFor((string) Str::uuid(), $this->kasir);
    }

    public function test_ten_syncs_of_one_key_make_one_sale_and_one_gap(): void
    {
        $unit = $this->unitWithStock(1);

        $outcomes = $this->race(array_fill(0, self::WORKERS, $this->payload($unit, 3)));

        $this->assertSame(1, $this->outcomesWith($outcomes, SyncResult::CREATED));
        $this->assertSame(self::WORKERS - 1, $this->outcomesWith($outcomes, SyncResult::DUPLICATE));
        $this->assertCount(1, array_unique(array_column($outcomes, 'sale_id')));
        $this->assertSame(1, Sale::count());
        $this->assertSame(2, StockGap::sole()->quantity_short);
        $this->assertSame(0, $unit->product->refresh()->stock_on_hand);
        $this->assertLedgerMatches($unit->product);
    }

    public function test_ten_syncs_of_different_keys_for_short_stock_all_record_and_the_ledger_holds(): void
    {
        $unit = $this->unitWithStock(3);

        $outcomes = $this->race(array_map(fn () => $this->payload($unit, 1), range(1, self::WORKERS)));

        $this->assertSame(self::WORKERS, $this->outcomesWith($outcomes, SyncResult::CREATED));
        $this->assertSame(self::WORKERS, Sale::count());
        $this->assertSame(self::WORKERS - 3, (int) StockGap::sum('quantity_short'));
        $this->assertSame(0, $unit->product->refresh()->stock_on_hand);
        $this->assertSame(0, Product::where('stock_on_hand', '<', 0)->count());
        $this->assertLedgerMatches($unit->product);
    }

    public function test_ten_syncs_of_one_refused_key_keep_one_rejection(): void
    {
        $unit = $this->unitWithStock(5);

        $outcomes = $this->race(array_fill(0, self::WORKERS, $this->payload($unit, 1, unitPrice: $unit->sell_price + 1)));

        $this->assertSame(array_fill(0, self::WORKERS, RejectedSync::PRICE_MISMATCH), array_column($outcomes, 'reason'));
        $this->assertSame(1, RejectedSync::count());
        $this->assertSame(0, Sale::count());
        $this->assertSame(5, $unit->product->refresh()->stock_on_hand);
    }

    private function unitWithStock(int $stock): ProductUnit
    {
        $product = Product::factory()->create();
        StockMovement::record($product, $stock, 'adjustment', User::factory()->owner()->create(), 'Stok awal');
        $unit = $product->baseUnit();
        // Priced since a minute ago, so the payload's sold_at (whole seconds) is after the price row.
        PriceChange::where('product_unit_id', $unit->id)->update(['effective_at' => now()->subMinute()]);

        return $unit;
    }

    /** @return array<string, mixed> */
    private function payload(ProductUnit $unit, int $quantity, ?int $unitPrice = null): array
    {
        $total = $unit->sell_price * $quantity;

        return [
            'checkout_key' => (string) Str::uuid(),
            'device_id' => $this->device->id,
            'sold_at' => now()->toIso8601String(),
            'cashier_id' => $this->kasir->id,
            'lines' => [['product_unit_id' => $unit->id, 'quantity' => $quantity, 'unit_price' => $unitPrice ?? $unit->sell_price, 'promo_id' => null, 'manual_discount' => null]],
            'transaction_discount' => null,
            'payment' => ['method' => 'tunai', 'paid' => $total],
            'client_total' => $total,
        ];
    }

    /**
     * Starts one worker per payload. The workers queue on an advisory lock this test holds; once all are
     * waiting, it lets go and they sync together.
     *
     * @param  list<array<string, mixed>>  $payloads
     * @return list<array<string, mixed>>
     */
    private function race(array $payloads): array
    {
        DB::select('SELECT pg_advisory_lock(?)', [self::GATE]);

        $pool = Process::pool(function (Pool $pool) use ($payloads) {
            foreach ($payloads as $payload) {
                $pool->path(base_path())
                    ->env(['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'takar_test', 'DB_URL' => ''])
                    ->input(json_encode($payload))
                    ->timeout(120)
                    ->command([PHP_BINARY, 'tests/Concurrency/sync_worker.php', (string) self::GATE, $this->device->id, (string) $this->kasir->id]);
            }
        })->start();

        $deadline = time() + 60;
        while ($this->waitingAtGate() < count($payloads)) {
            $this->assertSame(count($payloads), $pool->running()->count(), 'A worker stopped before the gate.');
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
