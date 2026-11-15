<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Insert-only tables refuse UPDATE and DELETE at the database, whoever sends them. */
class ImmutableTablesTest extends TestCase
{
    use RefreshDatabase;

    public static function statements(): iterable
    {
        yield 'update' => ["UPDATE stock_movements SET reason = 'diubah'"];
        yield 'delete' => ['DELETE FROM stock_movements'];
    }

    #[DataProvider('statements')]
    public function test_stock_movements_are_insert_only(string $sql): void
    {
        DB::table('stock_movements')->insert([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 3,
            'type' => 'adjustment',
            'reason' => 'Stok awal',
            'user_id' => User::factory()->owner()->create()->id,
        ]);

        try {
            DB::statement($sql);
            $this->fail('The statement changed an insert-only table.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('stock_movements is insert-only', $e->getMessage());
        }
    }
}
