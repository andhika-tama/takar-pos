<?php

namespace Tests\Feature;

use App\Livewire\Dashboard;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Backup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** OPS-3, DATA-2, SC-17: nightly pg_dump with 14 kept, a restore command, and the dashboard's last-backup line and warning. */
class BackupTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    private const SOURCE = 'takar_backup_source';

    private const TARGET = 'takar_backup_target';

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        // Backups go to storage/backups: point storage at an empty folder so the checkout's own backups are never touched.
        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'takar-backup-test-'.Str::random(8);
        File::ensureDirectoryExists($this->storage.'/backups');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    /** A complete dump file with the given age, as pg_dump would leave it. */
    private function dump(string $name, int $hoursOld): string
    {
        $path = $this->storage.'/backups/'.$name;
        file_put_contents($path, 'PGDMP '.$name);
        touch($path, now()->subHours($hoursOld)->getTimestamp());

        return $path;
    }

    /** pg_dump stand-in: writes the file named in --file=, then exits with the given code. */
    private function fakePgDump(int $exitCode = 0): void
    {
        Process::fake(function (PendingProcess $process) use ($exitCode) {
            $file = Str::after(collect($process->command)->first(fn ($arg) => str_starts_with($arg, '--file=')), '--file=');
            file_put_contents($file, 'PGDMP half or whole');

            return Process::result(errorOutput: $exitCode ? 'pg_dump: error: connection refused' : '', exitCode: $exitCode);
        });
    }

    public function test_the_fifteenth_backup_removes_the_oldest(): void
    {
        foreach (range(1, 14) as $day) {
            $this->dump(sprintf('takar-202612%02d-020000.dump', $day), (15 - $day) * 24);
        }
        $this->fakePgDump();

        $this->artisan('takar:backup')->assertSuccessful();

        $files = array_map('basename', glob($this->storage.'/backups/*'));
        $this->assertCount(14, $files);
        $this->assertNotContains('takar-20261201-020000.dump', $files);
        $this->assertContains('takar-20261202-020000.dump', $files);
        $this->assertEqualsWithDelta(now()->getTimestamp(), Backup::lastSuccessfulAt()->getTimestamp(), 5, 'the new dump is the newest');
        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === 'pg_dump'
            && in_array('--format=custom', $process->command, true)
            && ! str_contains(implode(' ', $process->command), 'password') // the password travels in PGPASSWORD only
            && $process->environment['PGPASSWORD'] === config('database.connections.pgsql.password'));
    }

    public function test_a_failed_dump_leaves_no_backup_behind(): void
    {
        $this->fakePgDump(exitCode: 1);

        $this->artisan('takar:backup')->assertFailed();

        $this->assertSame([], glob($this->storage.'/backups/*'));
        $this->assertNull(Backup::lastSuccessfulAt());
    }

    public function test_last_successful_backup_is_the_newest_complete_dump(): void
    {
        $this->assertNull(Backup::lastSuccessfulAt());

        $this->dump('takar-20261217-020000.dump', 50);
        $newest = $this->dump('takar-20261218-020000.dump', 26);
        file_put_contents($this->storage.'/backups/takar-20261219-020000.dump.part', 'half-written'); // a dump still running never counts

        $this->assertSame(filemtime($newest), Backup::lastSuccessfulAt()->getTimestamp());
        $this->assertSame(basename($newest), basename(Backup::latest()));
    }

    public function test_restore_refuses_a_database_with_data_unless_forced(): void
    {
        $file = $this->dump('takar-20261218-020000.dump', 1);
        Product::factory()->create();
        Process::fake();

        $this->artisan('takar:restore', ['file' => basename($file)])
            ->expectsOutputToContain(__('The database already has products or sales.'))
            ->assertFailed();
        Process::assertNothingRan();

        $this->artisan('takar:restore', ['file' => $file, '--force' => true])->assertSuccessful();
        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === 'pg_restore' && end($process->command) === $file);
    }

    public function test_restore_refuses_a_missing_file(): void
    {
        Process::fake();

        $this->artisan('takar:restore', ['file' => 'nope.dump'])->assertFailed();

        Process::assertNothingRan();
    }

    /** SC-17: a real pg_dump of committed data, restored into a fresh install (migrated and seeded, as docker/setup.sh leaves it), passes stock:verify with the same sales. */
    public function test_a_backup_restores_into_a_fresh_install_that_passes_stock_verify(): void
    {
        if (! Process::run([Backup::binary('pg_dump'), '--version'])->successful()) {
            $this->markTestSkipped('pg_dump was not found (set PG_BIN_DIR, or run in the compose test service: docker compose --profile test run --rm --build test php artisan test --filter=BackupTest).');
        }

        // CREATE DATABASE cannot run inside RefreshDatabase's transaction, so it gets its own connection.
        config(['database.connections.backup_admin' => config('database.connections.pgsql')]);
        $admin = DB::connection('backup_admin');
        foreach ([self::SOURCE, self::TARGET] as $name) {
            $admin->statement("DROP DATABASE IF EXISTS $name WITH (FORCE)");
            $admin->statement("CREATE DATABASE $name");
            config(["database.connections.$name" => ['database' => $name] + config('database.connections.pgsql')]);
        }

        try {
            // The source is a separate database, so the fixture is committed (pg_dump cannot see an open transaction).
            DB::setDefaultConnection(self::SOURCE);
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $owner = User::factory()->owner()->create();
            $product = Product::factory()->create(['name' => 'Teh Botol']);
            StockMovement::record($product, 40, 'adjustment', $owner, 'Stok awal');
            $this->sell($owner, [[$product->baseUnit(), 3]]);
            $this->sell($owner, [[$product->baseUnit(), 2]]);
            $this->artisan('takar:backup')->assertSuccessful();

            // The README path: a fresh install is already migrated and seeded, so --clean must drop its tables, triggers and indexes.
            DB::setDefaultConnection(self::TARGET);
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
            $this->artisan('takar:restore', ['file' => basename(Backup::latest())])->assertSuccessful();

            $this->artisan('stock:verify')->assertSuccessful();
            $this->assertSame(2, DB::table('sales')->count());
            $this->assertSame(35, (int) DB::table('products')->where('name', 'Teh Botol')->value('stock_on_hand'));
        } finally {
            DB::setDefaultConnection('pgsql');
            foreach ([self::SOURCE, self::TARGET] as $name) {
                DB::purge($name);
                $admin->statement("DROP DATABASE IF EXISTS $name WITH (FORCE)");
            }
            DB::purge('backup_admin');
        }
    }

    public function test_dashboard_warns_when_the_newest_backup_is_older_than_48_hours(): void
    {
        $owner = User::factory()->owner()->create();

        $none = Livewire::actingAs($owner)->test(Dashboard::class)->viewData('notices');
        $this->assertSame([__('No backup yet.')], array_column($none, 'text'));
        $this->assertSame(['warning', route('data')], [$none[0]['tone'], $none[0]['href']]);

        $old = $this->dump('takar-20261216-020000.dump', 49);
        $notices = Livewire::actingAs($owner)->test(Dashboard::class)->viewData('notices');
        $this->assertSame([__('More than 48 hours since the last backup.')], array_column($notices, 'text'));

        touch($old, now()->subHours(47)->getTimestamp());
        $this->actingAs($owner)->get('/')->assertOk()
            ->assertDontSee(__('More than 48 hours since the last backup.'))
            ->assertSee(__('Last backup: :time', ['time' => waktu(Backup::lastSuccessfulAt(), 'Asia/Jakarta')]));
        $this->assertSame([], Livewire::actingAs($owner)->test(Dashboard::class)->viewData('notices'));
    }
}
