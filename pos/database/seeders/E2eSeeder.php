<?php

namespace Database\Seeders;

use App\Actions\AdjustStock;
use App\Enums\Role;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Fixtures for the Playwright suite (tests/e2e), run after migrate:fresh on the e2e database only.
 * No factories: the production image that CI's e2e job runs in has no Faker.
 */
class E2eSeeder extends Seeder
{
    public function run(): void
    {
        $owner = $this->user('Owner', 'owner', 'owner-e2e-pass', Role::Owner);
        $this->user('Kasir Satu', 'kasir', 'kasir-e2e-pass', Role::Kasir);
        $this->user('Kasir Dua', 'kasir2', 'kasir2-e2e-pass', Role::Kasir);

        $minuman = Category::create(['name' => 'Minuman']);
        $sembako = Category::create(['name' => 'Sembako']);

        $teh = $this->product('Teh Botol', $minuman, 5000, '8991000000011');
        ProductUnit::create(['product_id' => $teh->id, 'name' => 'dus', 'factor' => 24, 'sell_price' => 110000, 'barcode' => '8991000000028']);
        $this->product('Indomie Goreng', $sembako, 3500, '8991000000035');
        $this->product('Gula 1kg', $sembako, 18000, '8991000000042');
        // Enough distinct products for a 30-line cart.
        for ($i = 1; $i <= 30; $i++) {
            $this->product(sprintf('Produk %02d', $i), $sembako, 1000 + $i * 100, null);
        }

        // A draft supplier order (Task 35): 2 dus of Teh Botol.
        $supplier = Supplier::create(['name' => 'CV Maju Jaya', 'lead_time_days' => 2, 'min_order_qty' => 1, 'whatsapp' => '6281234567890']);
        $teh->update(['supplier_id' => $supplier->id]);
        SupplierOrder::create(['supplier_id' => $supplier->id, 'status' => 'draft', 'created_by' => $owner->id])
            ->items()->create(['product_unit_id' => $teh->units()->where('factor', 24)->value('id'), 'quantity' => 2]);

        foreach (Product::all() as $product) {
            app(AdjustStock::class)->handle($product, 10000, 'Stok awal', $owner);
        }
    }

    private function user(string $name, string $username, string $password, Role $role): User
    {
        $user = new User(['name' => $name, 'username' => $username, 'password' => $password]);
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function product(string $name, Category $category, int $price, ?string $barcode): Product
    {
        $product = Product::create(['name' => $name, 'category_id' => $category->id, 'cost_price' => intdiv($price * 8, 10), 'low_stock_threshold' => 5]);
        ProductUnit::create(['product_id' => $product->id, 'name' => 'pcs', 'factor' => 1, 'sell_price' => $price, 'barcode' => $barcode]);

        return $product;
    }
}
