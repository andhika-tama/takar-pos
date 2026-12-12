<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SellsProducts;
use Tests\TestCase;

/** Insert-only tables refuse UPDATE, DELETE and TRUNCATE at the database, whoever sends them. */
class ImmutableTablesTest extends TestCase
{
    use RefreshDatabase, SellsProducts;

    public static function statements(): iterable
    {
        foreach (['sales', 'sale_items', 'payments', 'stock_movements'] as $table) {
            yield "$table update" => [$table, 'UPDATE', "UPDATE $table SET id = id"];
            yield "$table delete" => [$table, 'DELETE', "DELETE FROM $table"];
            // CASCADE gets past the foreign keys, so only the trigger can refuse it.
            yield "$table truncate" => [$table, 'TRUNCATE', "TRUNCATE $table CASCADE"];
        }
    }

    #[DataProvider('statements')]
    public function test_insert_only_tables_refuse_changes(string $table, string $operation, string $sql): void
    {
        $owner = User::factory()->owner()->create();
        $product = Product::factory()->create();
        StockMovement::record($product, 3, 'adjustment', $owner, 'Stok awal');
        $this->sell($owner, [[$product->baseUnit(), 1]]);

        try {
            DB::statement($sql);
            $this->fail('The statement changed an insert-only table.');
        } catch (QueryException $e) {
            $this->assertStringContainsString("$table is insert-only: $operation refused", $e->getMessage());
        }
    }
}
