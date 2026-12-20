<?php

/*
 * SC-4: checkout p95 at the server under 500 ms, against the demo shop (50,000 seeded sales, a promo running).
 *
 *   php artisan db:seed --class=DemoSeeder   (once, into an empty database, with TAKAR_DEMO=true)
 *   php tests/perf/checkout.php [requests=200]
 *
 * Signs in as the demo Kasir and sends real checkout requests through the HTTP kernel (session, CSRF, validation,
 * pricing, stock), each cart with a promo line and a multi-unit line. Server time only: no network or Caddy.
 * Everything runs inside one transaction that is rolled back, so the demo stays as seeded. Exits 1 when p95 >= 500 ms
 * or a checkout fails.
 */

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ShopSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Pricing;
use App\Support\PromoResolver;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$requests = max(200, (int) ($argv[1] ?? 200));
$cookies = [];
$send = function (string $method, string $uri, array $params = [], array $server = [], ?string $body = null) use ($kernel, &$cookies) {
    $request = Request::create($uri, $method, $params, $cookies, [], $server + ['HTTP_ACCEPT' => 'text/html'], $body);
    $started = hrtime(true);
    $response = $kernel->handle($request);
    $ms = (hrtime(true) - $started) / 1e6;
    $kernel->terminate($request, $response);
    foreach ($response->headers->getCookies() as $cookie) {
        $cookies[$cookie->getName()] = $cookie->getValue();
    }

    return [$response, $ms];
};
$fail = function (string $message) {
    DB::rollBack();
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
};

DB::beginTransaction();

[$page] = $send('GET', '/login');
preg_match('/name="_token" value="([^"]+)"/', $page->getContent(), $m) || $fail('No sign-in form at /login.');
[$signedIn] = $send('POST', '/login', ['_token' => $m[1], 'username' => 'kasir', 'password' => config('takar.demo_password')]);
[$till] = $send('GET', '/pos');
if (! $signedIn->isRedirect() || $till->getStatusCode() !== 200) {
    $fail('Could not sign in as the demo Kasir (username kasir, DEMO_PASSWORD). Seed the demo shop first.');
}
preg_match('/name="csrf-token" content="([^"]+)"/', $till->getContent(), $m) || $fail('No csrf-token meta on /pos.');
$token = $m[1];

$units = ProductUnit::with('product')->whereNull('deactivated_at')->whereHas('product', fn ($q) => $q->whereNull('deactivated_at'))->get();
$promoted = $units->filter(fn ($u) => $u->factor === 1 && PromoResolver::forProduct($u->product, now()))->values();
$multi = $units->filter(fn ($u) => $u->factor > 1)->values();
$plain = $units->filter(fn ($u) => $u->factor === 1)->values();
if ($promoted->isEmpty() || $multi->isEmpty()) {
    $fail('The demo needs a running promo and multi-unit products.');
}
// Enough stock for every cart, through the ledger (rolled back with the rest), so no line is ever short.
$owner = User::where('username', 'owner')->sole();
foreach (Product::whereIn('id', $units->pluck('product_id')->unique())->get() as $product) {
    StockMovement::record($product, $requests * 2 * $units->max('factor'), 'adjustment', $owner, 'perf');
}
$settings = ShopSetting::current();
$taxBp = $settings->tax_enabled ? $settings->tax_rate_bp : 0;

$before = DB::table('sales')->max('id');
$times = [];
$failures = 0;
for ($i = 0; $i < $requests; $i++) {
    // A promo line, a multi-unit line and up to two more, one line per product.
    $promoLine = $promoted->random();
    $lines = collect([$promoLine, $multi->where('product_id', '!=', $promoLine->product_id)->random(), ...$plain->random(random_int(0, 2))])
        ->unique('product_id')->map(fn ($u) => [$u, random_int(1, 2)])->values()->all();
    $promos = array_map(fn ($l) => PromoResolver::forProduct($l[0]->product, now()), $lines);
    $total = Pricing::price(array_map(fn ($l, $promo) => [
        'unit_price' => $l[0]->sell_price, 'tiers' => $l[0]->tiers, 'quantity' => $l[1], 'base_quantity' => $l[1] * $l[0]->factor,
        'promo' => $promo ? ['type' => $promo->discount_type, 'value' => $promo->discount_value] : null,
    ], $lines, $promos), null, $taxBp)->grandTotal;

    [$response, $ms] = $send('POST', '/pos/checkout', [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token,
    ], json_encode([
        'checkout_key' => (string) Str::uuid(),
        'lines' => array_map(fn ($l, $promo) => ['product_unit_id' => $l[0]->id, 'quantity' => $l[1], 'manual_discount' => null, 'promo_id' => $promo?->id], $lines, $promos),
        'transaction_discount' => null,
        'payment' => ['method' => 'tunai', 'paid' => $total],
        'client_total' => $total,
    ]));
    $times[] = $ms;
    if ($response->getStatusCode() !== 201) {
        $failures++;
        fwrite(STDERR, "Checkout {$i}: HTTP {$response->getStatusCode()} ".substr($response->getContent(), 0, 300).PHP_EOL);
    }
}

$sales = DB::table('sales')->count();
$lines = DB::table('sale_items')->where('sale_id', '>', $before)
    ->selectRaw("COUNT(*) FILTER (WHERE price_source = 'promo') AS promo, COUNT(*) FILTER (WHERE unit_factor > 1) AS multi")->first();
DB::rollBack();

sort($times);
$at = fn (float $p) => $times[max(0, (int) ceil($p * count($times)) - 1)];
printf("Checkout at the server, %d requests against %d sales (%d promo lines, %d multi-unit lines): p50 %.1f ms, p95 %.1f ms, max %.1f ms, %d failed.\n",
    count($times), $sales, $lines->promo, $lines->multi, $at(0.5), $at(0.95), end($times), $failures);

exit($at(0.95) >= 500 || $failures > 0 ? 1 : 0);
