<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/** DATA-1, OPS-3: the Owner's "Data & cadangan" page, the newest backup and every table as CSV in one ZIP. */
class DataDownloadTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'takar-data-test-'.Str::random(8);
        File::ensureDirectoryExists($this->storage.'/backups');
        $this->app->useStoragePath($this->storage);
        $this->owner = User::factory()->owner()->create(['username' => 'pemilik']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    private function dump(string $name, int $hoursOld, string $content = 'PGDMP'): void
    {
        file_put_contents($this->storage.'/backups/'.$name, $content);
        touch($this->storage.'/backups/'.$name, now()->subHours($hoursOld)->getTimestamp());
    }

    public function test_the_owner_sees_both_downloads_with_size_and_time(): void
    {
        $this->dump('takar-20261219-020000.dump', 3, str_repeat('x', 2560));

        $this->actingAs($this->owner)->get('/data')->assertOk()
            ->assertSee(__('Download the latest backup'))
            ->assertSee(__('Download all data (CSV)'))
            ->assertSee('2,5 KB')
            ->assertSee(__('Last backup: :time', ['time' => waktu(now()->subHours(3), 'Asia/Jakarta')]))
            ->assertDontSee(__('More than 48 hours since the last backup.'));
    }

    public function test_the_page_warns_without_a_recent_backup(): void
    {
        $this->actingAs($this->owner)->get('/data')->assertOk()->assertSee(__('No backup yet.'));

        $this->dump('takar-20261216-020000.dump', 49);
        $this->actingAs($this->owner)->get('/data')->assertOk()->assertSee(__('More than 48 hours since the last backup.'));
    }

    public function test_the_latest_backup_downloads_the_newest_dump(): void
    {
        $this->actingAs($this->owner)->get('/data/backup/latest')->assertNotFound();

        $this->dump('takar-20261218-020000.dump', 26, 'older');
        $this->dump('takar-20261219-020000.dump', 2, 'newest');

        $response = $this->actingAs($this->owner)->get('/data/backup/latest')->assertOk()
            ->assertDownload('takar-20261219-020000.dump');
        $this->assertSame('newest', file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_the_csv_zip_has_one_file_per_table_without_passwords_or_tokens(): void
    {
        Product::factory()->create(['name' => 'Kopi "Kapal", 25 g']);

        $response = $this->actingAs($this->owner)->get('/data/csv')->assertOk();
        $this->assertMatchesRegularExpression('/filename=takar-data-\d{8}-\d{6}\.zip/', $response->headers->get('content-disposition'));

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[] = $zip->getNameIndex($i);
        }
        $tables = array_column(DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename"), 'tablename');
        $this->assertSame(array_map(fn ($t) => "$t.csv", $tables), $files);

        $users = array_map('str_getcsv', explode("\n", trim($zip->getFromName('users.csv'))));
        $this->assertContains('username', $users[0]);
        $this->assertNotContains('password', $users[0]);
        $this->assertNotContains('remember_token', $users[0]);
        $this->assertContains('pemilik', array_column($users, array_search('username', $users[0])));
        $this->assertStringNotContainsString($this->owner->password, $zip->getFromName('users.csv'));

        $products = array_map('str_getcsv', explode("\n", trim($zip->getFromName('products.csv'))));
        $this->assertSame('Kopi "Kapal", 25 g', $products[1][array_search('name', $products[0])]);

        $this->assertSame(['user_id', 'ip_address', 'user_agent', 'last_activity'], str_getcsv(trim($zip->getFromName('sessions.csv'))), 'session ids are bearer tokens');
        $zip->close();
    }

    public function test_a_kasir_cannot_reach_the_data_page_or_downloads(): void
    {
        $kasir = User::factory()->kasir()->create();
        $this->dump('takar-20261219-020000.dump', 2);

        foreach (['/data', '/data/backup/latest', '/data/csv'] as $url) {
            $this->actingAs($kasir)->get($url)->assertForbidden();
        }
    }
}
