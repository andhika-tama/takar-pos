<?php

namespace Database\Seeders;

use App\Actions\CloseDay;
use App\Actions\SavePromo;
use App\Actions\SyncOfflineSale;
use App\Actions\SyncResult;
use App\Enums\Role;
use App\Models\Category;
use App\Models\DayClosing;
use App\Models\Device;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Promo;
use App\Models\PurchaseReceipt;
use App\Models\Sale;
use App\Models\ShopSetting;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Pricing;
use App\Support\PromoResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * DEMO-1, DEMO-2: a synthetic warung sembako (docs/seed-generator.md). A year of history is bulk-inserted, priced by
 * Pricing with exact integer rupiah and every line in the ledger; the last bit (offline sync, a stock gap, a closed
 * day, the promos) goes through the real actions. Refuses unless TAKAR_DEMO is on, and a database that already has
 * sales or products.
 */
class DemoSeeder extends Seeder
{
    private const RANDOM_SEED = 20261220;

    /** 53 weeks: every weekday 53 times, and a Lebaran in every window (see lebarans()). */
    private const DAYS = 371;

    /** Known Lebaran (Idul Fitri) dates; Ramadan is the 30 days before. */
    private const LEBARAN = ['2025-03-31', '2026-03-20', '2027-03-10', '2028-02-27', '2029-02-14'];

    /** ISO weekday => relative traffic: weekends sell more. */
    private const WEEKDAY = [1 => 90, 2 => 85, 3 => 90, 4 => 95, 5 => 105, 6 => 120, 7 => 115];

    /** Local hour => relative traffic. */
    private const HOURS = [6 => 3, 7 => 6, 8 => 6, 9 => 5, 10 => 4, 11 => 4, 12 => 3, 13 => 3, 14 => 3, 15 => 4, 16 => 6, 17 => 7, 18 => 6, 19 => 5, 20 => 3, 21 => 1];

    /** Name, lead time in days, minimum order, delivery weekday. */
    private const SUPPLIERS = [
        ['CV Sumber Pangan', 3, 5, 1],
        ['UD Maju Jaya', 5, 6, 3],
        ['Toko Grosir Sentosa', 2, 4, 5],
        ['PT Distribusi Nusantara', 7, 10, 2],
    ];

    /**
     * Name, category, supplier, cost per pcs, sales weight, Ramadan boost, units [name, factor, price, tiers [min_qty, unit_price]].
     * The base unit (pcs) comes first. A row ending in 'loose' is sold loose, without a barcode.
     */
    private const CATALOG = [
        ['Beras Premium 5kg', 'Beras & Tepung', 0, 62000, 9, 1.2, [['pcs', 1, 70000]]],
        ['Beras Medium 5kg', 'Beras & Tepung', 0, 54000, 11, 1.2, [['pcs', 1, 61000]]],
        ['Tepung Terigu 1kg', 'Beras & Tepung', 0, 10500, 5, 2.4, [['pcs', 1, 13000], ['dus', 10, 125000]]],
        ['Tepung Tapioka 500g', 'Beras & Tepung', 0, 5500, 1, 1.5, [['pcs', 1, 7500]]],
        ['Minyak Goreng 1L', 'Minyak & Gula', 1, 15500, 12, 1.5, [['pcs', 1, 18500, [[6, 18000]]], ['dus', 12, 216000]]],
        ['Minyak Goreng 2L', 'Minyak & Gula', 1, 30000, 10, 1.5, [['pcs', 1, 36000], ['dus', 6, 210000]]],
        ['Gula Pasir 1kg', 'Minyak & Gula', 1, 15000, 11, 2.2, [['pcs', 1, 18000, [[5, 17500]]]]],
        ['Gula Merah 500g', 'Minyak & Gula', 1, 9000, 1.8, 2, [['pcs', 1, 12000]]],
        ['Mentega 200g', 'Minyak & Gula', 1, 8000, 2, 2.6, [['pcs', 1, 10500]]],
        ['Mi Instan Goreng', 'Mi & Instan', 3, 2800, 16, 1, [['pcs', 1, 3500, [[10, 3300]]], ['dus', 40, 132000]]],
        ['Mi Instan Kuah Ayam', 'Mi & Instan', 3, 2700, 14, 1, [['pcs', 1, 3500], ['dus', 40, 130000]]],
        ['Mi Instan Kuah Soto', 'Mi & Instan', 3, 2700, 9, 1, [['pcs', 1, 3500], ['dus', 40, 130000]]],
        ['Sarden Kaleng 155g', 'Mi & Instan', 3, 8500, 3, 1.3, [['pcs', 1, 11000]]],
        ['Kornet 200g', 'Mi & Instan', 3, 17000, 1, 1.3, [['pcs', 1, 21000]]],
        ['Air Mineral 600ml', 'Minuman', 2, 2200, 13, 1.2, [['pcs', 1, 3500], ['dus', 24, 72000]]],
        ['Air Galon Isi Ulang', 'Minuman', 2, 5000, 6, 1.1, [['pcs', 1, 7000]], 'loose'],
        ['Teh Celup 25s', 'Minuman', 2, 5500, 5, 1.6, [['pcs', 1, 7500]]],
        ['Kopi Sachet', 'Minuman', 2, 1200, 13, 0.9, [['pcs', 1, 2000], ['renceng', 10, 18000, [[5, 17000]]]]],
        ['Teh Botol 450ml', 'Minuman', 2, 3500, 7, 1.3, [['pcs', 1, 5000], ['dus', 24, 108000]]],
        ['Sirup Cocopandan 460ml', 'Minuman', 2, 16000, 0.8, 6, [['pcs', 1, 21000]]],
        ['Susu Kental Manis Sachet', 'Susu', 2, 1300, 6, 2, [['pcs', 1, 2000], ['renceng', 6, 11000]]],
        ['Susu UHT 1L', 'Susu', 2, 17000, 2.5, 1.3, [['pcs', 1, 20000]]],
        ['Susu Bubuk 400g', 'Susu', 2, 38000, 1, 1.1, [['pcs', 1, 45000]]],
        ['Telur Ayam 1kg', 'Bumbu & Dapur', 0, 25000, 12, 1.8, [['pcs', 1, 29000]], 'loose'],
        ['Garam Halus 250g', 'Bumbu & Dapur', 0, 2000, 4, 1.2, [['pcs', 1, 3000]]],
        ['Kecap Manis 275ml', 'Bumbu & Dapur', 1, 10000, 5, 1.5, [['pcs', 1, 13000]]],
        ['Saus Sambal 135ml', 'Bumbu & Dapur', 1, 6000, 3.5, 1.3, [['pcs', 1, 8500]]],
        ['Bumbu Penyedap Sachet', 'Bumbu & Dapur', 1, 400, 8, 1.4, [['pcs', 1, 1000], ['renceng', 12, 10000]]],
        ['Santan Instan 65ml', 'Bumbu & Dapur', 1, 2500, 4, 2.6, [['pcs', 1, 3500]]],
        ['Sabun Mandi Batang', 'Sabun & Kebersihan', 3, 3000, 5, 1, [['pcs', 1, 4000]]],
        ['Sampo Sachet', 'Sabun & Kebersihan', 3, 500, 7, 1, [['pcs', 1, 1000], ['renceng', 12, 10500]]],
        ['Pasta Gigi 75g', 'Sabun & Kebersihan', 3, 7000, 3, 1, [['pcs', 1, 9500]]],
        ['Deterjen Bubuk 800g', 'Sabun & Kebersihan', 3, 16000, 4.5, 1.2, [['pcs', 1, 20000]]],
        ['Sabun Cuci Piring 400ml', 'Sabun & Kebersihan', 3, 8000, 4, 1.1, [['pcs', 1, 10500]]],
        ['Rokok Kretek 12s', 'Rokok', 2, 19500, 12, 0.7, [['pcs', 1, 22000]]],
        ['Rokok Filter 16s', 'Rokok', 2, 26000, 10, 0.7, [['pcs', 1, 29000]]],
        ['Korek Api Gas', 'Rokok', 2, 1500, 2, 0.8, [['pcs', 1, 3000]]],
        ['Biskuit Kelapa 300g', 'Camilan', 1, 8500, 3, 2.8, [['pcs', 1, 11500]]],
        ['Wafer Cokelat', 'Camilan', 1, 1500, 6, 1.3, [['pcs', 1, 2500]]],
        ['Keripik Singkong 80g', 'Camilan', 1, 4000, 4.5, 1.4, [['pcs', 1, 6000]]],
        ['Permen Mint', 'Camilan', 1, 300, 5, 1, [['pcs', 1, 500]]],
        ['Kurma 500g', 'Camilan', 1, 28000, 0.1, 40, [['pcs', 1, 38000]]],
        ['Gas Elpiji 3kg', 'Rumah Tangga', 0, 18000, 7, 1.2, [['pcs', 1, 22000]], 'loose'],
        ['Baterai AA 2s', 'Rumah Tangga', 3, 6000, 0.25, 1, [['pcs', 1, 9000]]],
        ['Lampu LED 9W', 'Rumah Tangga', 3, 17000, 0.3, 1, [['pcs', 1, 24000]]],
        ['Obat Nyamuk Bakar', 'Rumah Tangga', 3, 4000, 2, 1, [['pcs', 1, 5500]]],
    ];

    /** Sold out at the end: its supplier stopped delivering four weeks ago, so an offline sale opens a stock gap. */
    private const GAP_PRODUCT = 'Lampu LED 9W';

    // Private, so nothing else in the process can shift the stream.
    private Randomizer $random;

    private string $zone;

    private int $taxBp;

    private User $owner;

    private User $kasir;

    /** @var list<object> working copies: id, name, units, weights, running stock and daily sales */
    private array $products = [];

    /** @var list<array{id: int, name: string, type: string, value: int, from: CarbonImmutable, to: CarbonImmutable, covers: list<int>}> */
    private array $promos = [];

    /** @var array<string, list<array<string, mixed>>> rows waiting for a bulk insert */
    private array $pending = [];

    private int $saleId = 0;

    private int $saleItemId = 0;

    public static function shopIsEmpty(): bool
    {
        return ! Sale::exists() && ! Product::exists();
    }

    public function run(): void
    {
        // It resets the owner account to the demo password, so only a declared demo install may run it.
        if (! config('takar.demo')) {
            throw new RuntimeException(__('Set TAKAR_DEMO=true to seed the demo shop.'));
        }
        // A live shop's records must never mix with synthetic ones.
        if (! self::shopIsEmpty()) {
            throw new RuntimeException(__('The demo shop is only seeded into an empty database: this one already has products or sales.'));
        }
        $password = config('takar.demo_password');
        if (strlen($password) < 8) {
            throw new RuntimeException(__('DEMO_PASSWORD must be at least 8 characters.'));
        }

        $this->random = new Randomizer(new Mt19937(self::RANDOM_SEED));
        $settings = ShopSetting::current();
        $this->zone = $settings->time_zone;
        $this->taxBp = $settings->tax_enabled ? $settings->tax_rate_bp : 0;
        $sales = config('takar.demo_sales');

        DB::transaction(function () use ($settings, $password, $sales) {
            $settings->update(['business_name' => 'Warung Contoh (Demo)', 'address' => 'Jl. Contoh No. 1, Bandung']);
            $this->owner = $this->account('Owner Demo', 'owner', $password, Role::Owner);
            $this->kasir = $this->account('Kasir Demo', 'kasir', $password, Role::Kasir);

            $today = CarbonImmutable::now($this->zone)->startOfDay();
            $start = $today->subDays(self::DAYS);
            $this->catalog($start);
            $this->promos($today);
            $this->history($start, $sales);
            $this->tail($today);
        });

        $this->command?->info(__('Demo shop seeded: :count sales.', ['count' => $sales]));
    }

    private function account(string $name, string $username, string $password, Role $role): User
    {
        $user = User::firstOrNew(['username' => $username]);
        $user->forceFill(['name' => $name, 'password' => $password, 'role' => $role, 'active' => true])->save();

        return $user;
    }

    private function catalog(CarbonImmutable $start): void
    {
        $suppliers = array_map(fn (array $s) => Supplier::create(['name' => $s[0], 'lead_time_days' => $s[1], 'min_order_qty' => $s[2]])->id, self::SUPPLIERS);
        $categories = [];
        $code = 0;
        $estimate = config('takar.demo_sales') / self::DAYS * 2.2 / array_sum(array_column(self::CATALOG, 4));

        foreach (self::CATALOG as $row) {
            [$name, $category, $supplier, $cost, $weight, $boost, $units] = $row;
            $categories[$category] ??= Category::create(['name' => $category])->id;
            $product = Product::create([
                'name' => $name, 'category_id' => $categories[$category], 'supplier_id' => $suppliers[$supplier], 'cost_price' => $cost,
                'low_stock_threshold' => max(3, (int) ceil($estimate * $weight * 3)),
            ]);

            $models = [];
            foreach ($units as $u) {
                $models[] = ProductUnit::create([
                    'product_id' => $product->id, 'name' => $u[0], 'factor' => $u[1], 'sell_price' => $u[2],
                    'tiers' => array_map(fn (array $t) => ['min_qty' => $t[0], 'unit_price' => $t[1]], $u[3] ?? []),
                    'barcode' => isset($row[7]) ? null : self::ean13('899'.sprintf('%09d', ++$code)),
                ]);
            }
            $purchase = end($models);
            $product->update(['purchase_unit_id' => $purchase->id]);

            $big = count($models) > 1 ? $purchase->factor : 1;
            $this->products[] = (object) [
                'id' => $product->id, 'name' => $name, 'cost' => $cost, 'supplier' => $supplier, 'supplierId' => $suppliers[$supplier], 'weight' => $weight, 'boost' => $boost,
                'units' => $models, 'purchase' => $purchase,
                // Base units a day, roughly: 12% of lines of a multi-unit product sell the big unit.
                'daily' => $estimate * $weight * ($big > 1 ? 0.88 * 1.4 + 0.12 * $big : 1.4),
                'stock' => 0, 'sold' => [],
            ];
        }

        // The prices were in force for the whole history, so an offline sale finds its price at its sale time (OFF-9).
        PriceChange::query()->update(['effective_at' => $start]);
        DB::table('products')->update(['created_at' => $start]);
    }

    /** One past and one running promo, through SavePromo (PROMO-1..PROMO-3). */
    private function promos(CarbonImmutable $today): void
    {
        $ids = fn (array $names) => array_values(array_map(fn ($p) => $p->id, array_filter($this->products, fn ($p) => in_array($p->name, $names, true))));
        $save = app(SavePromo::class);
        $save->handle($this->owner, ['name' => 'Promo Gajian', 'discount_type' => 'nominal', 'discount_value' => 500,
            'starts_at' => $today->subDays(35), 'ends_at' => $today->subDays(28),
            'product_ids' => $ids(['Minyak Goreng 1L', 'Minyak Goreng 2L', 'Gula Pasir 1kg']), 'category_ids' => []]);
        $save->handle($this->owner, ['name' => 'Promo Akhir Tahun', 'discount_type' => 'percent', 'discount_value' => 1000,
            'starts_at' => $today->subDays(5), 'ends_at' => $today->addDays(14),
            'product_ids' => $ids(['Mi Instan Goreng', 'Mi Instan Kuah Ayam', 'Mi Instan Kuah Soto', 'Teh Botol 450ml']), 'category_ids' => []]);

        foreach (Promo::with('products:id')->get() as $promo) {
            $this->promos[] = ['id' => $promo->id, 'name' => $promo->name, 'type' => $promo->discount_type, 'value' => $promo->discount_value,
                'from' => $promo->starts_at, 'to' => $promo->ends_at, 'covers' => $promo->products->modelKeys()];
        }
    }

    /** Exactly $total sales over DAYS days ending yesterday, spread by weekday, season and a little noise. */
    private function history(CarbonImmutable $start, int $total): void
    {
        $this->saleId = (int) DB::table('sales')->max('id');
        $this->saleItemId = (int) DB::table('sale_items')->max('id');

        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $day = $start->addDays($i);
            $days[] = [$day, self::WEEKDAY[$day->dayOfWeekIso] * $this->season($day)[0] * (0.85 + $this->random->nextFloat() * 0.3)];
        }
        $sum = array_sum(array_column($days, 1));
        $cumulative = 0.0;
        $given = 0;

        foreach ($days as $i => [$day, $weight]) {
            $cumulative += $weight;
            $upTo = (int) round($total * $cumulative / $sum);
            $this->restock($day, $i, self::DAYS - $i <= 28);
            $this->sellDay($day, $upTo - $given);
            $given = $upTo;
        }
        $this->flush();

        foreach (['sales' => $this->saleId, 'sale_items' => $this->saleItemId] as $table => $last) {
            if ($last > 0) {
                DB::select("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), ?)", [$last]);
            }
        }
        foreach ($this->products as $p) {
            DB::table('products')->where('id', $p->id)->update(['stock_on_hand' => $p->stock]);
        }
    }

    /** Each supplier delivers on its weekday, topping stock up to about three weeks of recent sales. */
    private function restock(CarbonImmutable $day, int $index, bool $lastWeeks): void
    {
        $due = [];
        foreach ($this->products as $p) {
            if (($index > 0 && $day->dayOfWeekIso !== self::SUPPLIERS[$p->supplier][3]) || ($lastWeeks && $p->name === self::GAP_PRODUCT)) {
                continue;
            }
            $recent = array_sum(array_slice($p->sold, -14));
            $target = (int) ceil($index < 14 ? $p->daily * 21 : $recent * 1.5);
            if ($p->stock < $target) {
                $due[$p->supplier][] = [$p, $target - $p->stock];
            }
        }
        foreach ($due as $lines) {
            $this->receive($lines, $day->setTime(5, 30));
        }
    }

    /** @param  list<array{object, int}>  $lines  product, base units wanted (rounded up to whole purchase units) */
    private function receive(array $lines, CarbonImmutable $at): void
    {
        $time = $at->format('Y-m-d H:i:sP');
        $receiptId = DB::table('purchase_receipts')->insertGetId([
            'supplier_id' => $lines[0][0]->supplierId, 'user_id' => $this->owner->id, 'created_at' => $time, 'updated_at' => $time,
        ]);
        foreach ($lines as [$p, $wanted]) {
            $unit = $p->purchase;
            $quantity = max(1, intdiv($wanted + $unit->factor - 1, $unit->factor));
            $this->queue('purchase_receipt_items', ['purchase_receipt_id' => $receiptId, 'product_unit_id' => $unit->id,
                'quantity' => $quantity, 'unit_factor' => $unit->factor, 'unit_cost' => $p->cost * $unit->factor]);
            $this->ledger($p, $quantity * $unit->factor, 'purchase', PurchaseReceipt::class, $receiptId, $this->owner->id, $time);
        }
    }

    private function sellDay(CarbonImmutable $day, int $count): void
    {
        [, $ramadan] = $this->season($day);
        $weights = array_map(fn ($p) => $p->weight * ($ramadan ? $p->boost : 1), $this->products);
        $times = [];
        for ($i = 0; $i < $count; $i++) {
            $times[] = $this->pick(self::HOURS) * 3600 + $this->random->getInt(0, 3599);
        }
        sort($times);

        $sold = array_fill(0, count($this->products), 0);
        foreach ($times as $seconds) {
            $this->sale($day->addSeconds($seconds), $weights, $sold);
        }
        foreach ($this->products as $i => $p) {
            $p->sold[] = $sold[$i];
        }
    }

    /** One sale of 1 to 4 lines, priced by Pricing exactly as Checkout prices it. */
    private function sale(CarbonImmutable $at, array $weights, array &$sold): void
    {
        do {
            $chosen = [];
            for ($n = $this->pick([1 => 40, 2 => 30, 3 => 20, 4 => 10]); $n > 0; $n--) {
                $i = $this->pick($weights);
                $p = $this->products[$i];
                if (isset($chosen[$i])) {
                    continue;
                }
                $big = count($p->units) > 1 && $this->random->getInt(1, 100) <= 12;
                $unit = $big ? end($p->units) : $p->units[0];
                $quantity = $big ? 1 : $this->pick([1 => 70, 2 => 22, 3 => 8]);
                if ($unit->tiers && $this->random->getInt(1, 100) <= 10) {
                    $quantity = $unit->tiers[0]['min_qty']; // a grosir buyer
                }
                $base = $quantity * $unit->factor;
                if ($p->stock < $base) {
                    if ($p->name === self::GAP_PRODUCT) {
                        continue; // sold out: the shelf caps the sale
                    }
                    // A top-up from the supplier, as a shop does when a spike empties the shelf.
                    $this->receive([[$p, $base + (int) ceil($p->daily * 7)]], $at->subMinutes(5));
                }
                $chosen[$i] = [$unit, $quantity];
            }
        } while ($chosen === []);

        $lines = $promos = [];
        foreach ($chosen as $i => [$unit, $quantity]) {
            $promo = $this->promoAt($this->products[$i]->id, $at);
            $promos[] = $promo;
            $lines[] = [
                'unit_price' => $unit->sell_price, 'tiers' => $unit->tiers, 'quantity' => $quantity, 'base_quantity' => $quantity * $unit->factor,
                'manual_discount' => ! $promo && $this->random->getInt(1, 100) <= 3 ? ['type' => 'percent', 'value' => 500] : null,
                'promo' => $promo ? ['type' => $promo['type'], 'value' => $promo['value']] : null,
            ];
        }
        $priced = Pricing::price($lines, null, $this->taxBp);
        $tx = null;
        if ($priced->netTotal >= 100000 && $this->random->getInt(1, 100) <= 10) {
            $tx = ['type' => 'nominal', 'value' => 2000];
            $priced = Pricing::price($lines, $tx, $this->taxBp);
        }

        $id = ++$this->saleId;
        $time = $at->format('Y-m-d H:i:sP');
        $cashier = $this->random->getInt(1, 10) === 1 ? $this->owner : $this->kasir;
        $this->queue('sales', [
            'id' => $id, 'checkout_key' => sprintf('00000000-0000-4000-8000-%012d', $id), 'cashier_id' => $cashier->id,
            'sold_at' => $time, 'received_at' => $time, 'created_at' => $time,
            'gross_total' => $priced->grossTotal, 'item_discount_total' => $priced->itemDiscountTotal,
            'transaction_discount_type' => $tx['type'] ?? null, 'transaction_discount_value' => $tx['value'] ?? null,
            'transaction_discount_amount' => $priced->transactionDiscountAmount, 'net_total' => $priced->netTotal,
            'tax_rate_bp' => $this->taxBp, 'tax_amount' => $priced->taxAmount, 'grand_total' => $priced->grandTotal,
        ]);

        $qris = $this->random->getInt(1, 100) <= 30;
        // Cash is paid exactly or with the next Rp5.000 up.
        $tendered = $qris || $this->random->getInt(1, 2) === 1 ? $priced->grandTotal : intdiv($priced->grandTotal + 4999, 5000) * 5000;
        $this->queue('payments', ['sale_id' => $id, 'method' => $qris ? 'qris' : 'tunai', 'amount_tendered' => $tendered,
            'change_amount' => $tendered - $priced->grandTotal, 'qris_confirmed' => $qris, 'qris_reference' => null]);

        $k = 0;
        foreach ($chosen as $i => [$unit, $quantity]) {
            $p = $this->products[$i];
            $line = $priced->lines[$k];
            $promo = $line['price_source'] === 'promo' ? $promos[$k] : null;
            $this->queue('sale_items', [
                'id' => ++$this->saleItemId, 'sale_id' => $id, 'product_id' => $p->id, 'product_unit_id' => $unit->id,
                'product_name' => $p->name, 'unit_name' => $unit->name, 'unit_factor' => $unit->factor,
                'quantity' => $quantity, 'base_quantity' => $quantity * $unit->factor, 'unit_cost' => $p->cost,
                'manual_discount_type' => $lines[$k]['manual_discount']['type'] ?? null, 'manual_discount_value' => $lines[$k]['manual_discount']['value'] ?? null,
                'promo_id' => $promo['id'] ?? null, 'promo_name' => $promo['name'] ?? null,
                ...$line, // unit_price, item_discount, price_source, transaction_discount_share, net_total, tax_share
            ]);
            $this->ledger($p, -$quantity * $unit->factor, 'sale', Sale::class, $id, $cashier->id, $time);
            $sold[$i] += $quantity * $unit->factor;
            $k++;
        }
    }

    /** Two tills sync offline sales (one oversells, opening a stock gap), then the Owner closes yesterday. */
    private function tail(CarbonImmutable $today): void
    {
        $unit = function (string $product, string $unit) {
            $p = collect($this->products)->firstWhere('name', $product);

            return collect($p->units)->firstWhere('name', $unit)->fresh('product');
        };
        $gapStock = Product::where('name', self::GAP_PRODUCT)->value('stock_on_hand');
        $tills = [
            'HP Kasir' => [[[$unit('Mi Instan Goreng', 'pcs'), 3], [$unit('Kopi Sachet', 'renceng'), 1]], [[$unit('Air Mineral 600ml', 'dus'), 1]]],
            'Tablet Toko' => [[[$unit('Teh Botol 450ml', 'pcs'), 2], [$unit('Gula Pasir 1kg', 'pcs'), 1]], [[$unit(self::GAP_PRODUCT, 'pcs'), $gapStock + 2]]],
        ];

        $minutes = 95;
        foreach ($tills as $label => $sales) {
            $device = Device::touchFor((string) Str::uuid(), $this->kasir, $label);
            foreach ($sales as $lines) {
                $result = app(SyncOfflineSale::class)->handle($this->offlineSale($device, $lines, now()->toImmutable()->subMinutes($minutes -= 10)), $device, $this->kasir);
                if ($result->status !== SyncResult::CREATED) {
                    throw new RuntimeException(__('A demo offline sale was refused: :reason', ['reason' => $result->reason_code]));
                }
            }
        }

        $yesterday = $today->subDay();
        $float = 200000;
        $probe = new DayClosing(['business_date' => $yesterday->toDateString(), 'opening_float' => $float, 'closed_at' => now()]);
        app(CloseDay::class)->handle($yesterday, $float, $probe->expectedCash(), null, $this->owner);
    }

    /** The body a till sends for a cash sale paid exactly, priced at $at as the till would. */
    private function offlineSale(Device $device, array $lines, CarbonImmutable $at): array
    {
        $promos = array_map(fn (array $l) => PromoResolver::forProduct($l[0]->product, $at), $lines);
        $priced = Pricing::price(array_map(fn (array $l, $promo) => [
            'unit_price' => $l[0]->sell_price, 'tiers' => $l[0]->tiers, 'quantity' => $l[1], 'base_quantity' => $l[1] * $l[0]->factor,
            'promo' => $promo ? ['type' => $promo->discount_type, 'value' => $promo->discount_value] : null,
        ], $lines, $promos), null, $this->taxBp);

        return [
            'checkout_key' => (string) Str::uuid(), 'device_id' => $device->id, 'sold_at' => $at->toIso8601String(), 'cashier_id' => $this->kasir->id,
            'lines' => array_map(fn (array $l, $promo, array $line) => ['product_unit_id' => $l[0]->id, 'quantity' => $l[1],
                'unit_price' => $line['unit_price'], 'promo_id' => $promo?->id, 'manual_discount' => null], $lines, $promos, $priced->lines),
            'transaction_discount' => null,
            'payment' => ['method' => 'tunai', 'paid' => $priced->grandTotal],
            'client_total' => $priced->grandTotal,
        ];
    }

    /** @return array{id: int, name: string, type: string, value: int}|null the promo in force (at most one per product: PROMO-3) */
    private function promoAt(int $productId, CarbonImmutable $at): ?array
    {
        foreach ($this->promos as $promo) {
            if ($at->gte($promo['from']) && $at->lt($promo['to']) && in_array($productId, $promo['covers'], true)) {
                return $promo;
            }
        }

        return null;
    }

    private function ledger(object $p, int $quantity, string $type, string $sourceType, int $sourceId, int $userId, string $time): void
    {
        $this->queue('stock_movements', ['product_id' => $p->id, 'quantity' => $quantity, 'type' => $type, 'reason' => null,
            'source_type' => $sourceType, 'source_id' => $sourceId, 'user_id' => $userId, 'created_at' => $time]);
        $p->stock += $quantity;
    }

    private function queue(string $table, array $row): void
    {
        $this->pending[$table][] = $row;
        if (count($this->pending[$table]) >= 1000) {
            $this->flush();
        }
    }

    /** Parents first: foreign keys are checked on insert. */
    private function flush(): void
    {
        foreach (['sales', 'payments', 'sale_items', 'purchase_receipt_items', 'stock_movements'] as $table) {
            if (! empty($this->pending[$table])) {
                DB::table($table)->insert($this->pending[$table]);
                $this->pending[$table] = [];
            }
        }
    }

    /**
     * The known dates, then one per year to 2040 stepped 354 days on from the last.
     * Approximate: a lunar year is about 354.4 days. Fine for synthetic demo data.
     *
     * @return list<string>
     */
    public static function lebarans(): array
    {
        $dates = self::LEBARAN;
        for ($date = CarbonImmutable::parse(end($dates)); count($dates) < 17; ) {
            $dates[] = ($date = $date->addDays(354))->toDateString();
        }

        return $dates;
    }

    /** @return array{float, bool} traffic factor, and whether it is Ramadan (some products sell far more) */
    private function season(CarbonImmutable $day): array
    {
        foreach (self::lebarans() as $lebaran) {
            $days = (int) CarbonImmutable::parse($lebaran, $this->zone)->diffInDays($day, false); // negative before Lebaran
            if ($days >= 0 && $days <= 1) {
                return [0.4, false]; // Lebaran itself: most people are home or away (mudik)
            }
            if ($days >= -7 && $days < 0) {
                return [1.8, true]; // the last week of Ramadan: Lebaran shopping
            }
            if ($days >= -30 && $days < -7) {
                return [1.25, true];
            }
        }

        return [1.0, false];
    }

    /** Weighted choice from key => weight. */
    private function pick(array $weights): int
    {
        $roll = $this->random->nextFloat() * array_sum($weights);
        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll < 0) {
                return $key;
            }
        }

        return array_key_last($weights);
    }

    /** A 12-digit code plus its EAN-13 check digit, so the demo barcodes scan if printed. */
    private static function ean13(string $digits): string
    {
        $sum = 0;
        foreach (str_split($digits) as $i => $d) {
            $sum += (int) $d * ($i % 2 ? 3 : 1);
        }

        return $digits.((10 - $sum % 10) % 10);
    }
}
