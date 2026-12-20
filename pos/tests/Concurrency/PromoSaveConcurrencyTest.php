<?php

namespace Tests\Concurrency;

use App\Models\Product;
use App\Models\Promo;
use App\Models\User;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * PROMO-3 under real concurrency: two PHP processes save overlapping promos for one product at the same moment.
 * Like CheckoutConcurrencyTest, it needs committed rows, so it migrates fresh before and after itself.
 */
class PromoSaveConcurrencyTest extends TestCase
{
    private const GATE = 1019; // advisory lock id the workers wait on

    protected function setUp(): void
    {
        parent::setUp();

        // The workers write committed rows: never point them at the dev database.
        $this->assertSame('takar_test', DB::connection()->getDatabaseName());
        Artisan::call('migrate:fresh');
        $this->beforeApplicationDestroyed(fn () => Artisan::call('migrate:fresh'));
    }

    public function test_two_parallel_saves_cannot_create_an_overlap(): void
    {
        $owner = User::factory()->owner()->create();
        $product = Product::factory()->create();
        $promo = fn (string $name) => [
            'name' => $name,
            'discount_type' => 'percent',
            'discount_value' => 1000,
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDays(3)->toIso8601String(),
            'product_ids' => [$product->id],
            'category_ids' => [],
        ];

        $outcomes = $this->race($owner, [$promo('Promo A'), $promo('Promo B')]);

        sort($outcomes);
        $this->assertSame(['refused', 'saved'], $outcomes);
        $this->assertSame(1, Promo::count());
    }

    /**
     * Starts one worker per promo. The workers queue on an advisory lock this test holds; once both are
     * waiting, it lets go and they save together.
     *
     * @param  list<array<string, mixed>>  $promos
     * @return list<string>
     */
    private function race(User $owner, array $promos): array
    {
        DB::select('SELECT pg_advisory_lock(?)', [self::GATE]);

        $pool = Process::pool(function (Pool $pool) use ($owner, $promos) {
            foreach ($promos as $promo) {
                $pool->path(base_path())
                    ->env(['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'takar_test', 'DB_URL' => ''])
                    ->input(json_encode($promo))
                    ->timeout(120)
                    ->command([PHP_BINARY, 'tests/Concurrency/promo_save_worker.php', (string) self::GATE, (string) $owner->id]);
            }
        })->start();

        $deadline = time() + 60;
        while (DB::table('pg_locks')->where('locktype', 'advisory')->where('objid', self::GATE)->where('granted', false)->count() < count($promos)) {
            $this->assertSame(count($promos), $pool->running()->count(), 'A worker stopped before the gate.');
            $this->assertLessThan($deadline, time(), 'The workers did not reach the gate.');
            usleep(50_000);
        }
        DB::select('SELECT pg_advisory_unlock(?)', [self::GATE]);

        return $pool->wait()->collect()->map(function ($result) {
            $this->assertTrue($result->successful(), $result->errorOutput().$result->output());

            return trim($result->output());
        })->values()->all();
    }
}
