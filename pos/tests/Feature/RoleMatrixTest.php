<?php

namespace Tests\Feature;

use App\Livewire\Categories;
use App\Livewire\Products;
use App\Livewire\Promos;
use App\Livewire\RejectedSales;
use App\Livewire\Reports\Omzet;
use App\Livewire\Restock;
use App\Livewire\Sales\Index as SalesIndex;
use App\Livewire\Settings;
use App\Livewire\Staff;
use App\Livewire\Stock\Adjustments;
use App\Livewire\Stock\Movements;
use App\Livewire\Stock\Receipts;
use App\Livewire\StockCount;
use App\Livewire\StockGaps;
use App\Livewire\SupplierOrders;
use App\Livewire\Suppliers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ACC-2: who may reach each route. Later tasks append their routes and Livewire actions here.
 */
class RoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * [method, uri, guest, owner, kasir, inactive kasir]. An int is the expected status;
     * a string is the path of the expected redirect.
     */
    private const ROUTES = [
        ['GET', '/up', 200, 200, 200, 200],
        ['GET', '/offline', 200, 200, 200, 200],
        ['GET', '/login', 200, '/', '/', '/'],
        ['POST', '/login', 302, '/', '/', '/'],
        ['POST', '/logout', '/login', '/login', '/login', '/login'],
        ['GET', '/', '/login', 200, '/pos', '/login'], // the Dashboard; DashboardTest proves a Kasir's Livewire update gets 403
        ['GET', '/pos', '/login', 200, 200, '/login'],
        ['POST', '/pos/checkout', '/login', 302, 302, '/login'], // 302: the empty body fails validation (a redirect back), so this proves access only; PaymentTest posts valid sales as both roles
        ['GET', '/api/till/snapshot', 401, 200, 200, '/login'], // /api paths answer JSON, so no redirect
        ['POST', '/api/devices', 401, 422, 422, '/login'], // 422: the empty body fails validation; TillSnapshotTest registers devices as both roles
        ['POST', '/api/sync/sales', 401, 422, 422, '/login'], // 422: the empty body is an invalid payload; SyncRouteTest syncs real sales as both roles
        ['GET', '/sales/{sale}/receipt', '/login', 404, 404, 404], // 404: no such sale (the model binding runs before the active check); ReceiptTest opens a real one
        ['GET', '/closing', '/login', 200, 200, '/login'], // Owner-only actions inside are covered in DayClosingTest
        ['GET', '/sales', '/login', 200, 403, '/login'],
        ['GET', '/sales/rejected', '/login', 200, 403, '/login'],
        ['GET', '/sales/{sale}', '/login', 404, 404, 404], // 404: no such sale (binding runs before the role check); SalesListTest proves the 403 for a real sale
        ['GET', '/staff', '/login', 200, 403, '/login'],
        ['GET', '/products', '/login', 200, 403, '/login'],
        ['GET', '/categories', '/login', 200, 403, '/login'],
        ['GET', '/suppliers', '/login', 200, 403, '/login'],
        ['GET', '/promos', '/login', 200, 403, '/login'],
        ['GET', '/settings', '/login', 200, 403, '/login'],
        ['GET', '/stock/receipts', '/login', 200, 403, '/login'],
        ['GET', '/stock/adjustments', '/login', 200, 403, '/login'],
        ['GET', '/stock/counts', '/login', 200, 403, '/login'],
        ['GET', '/stock/gaps', '/login', 200, 403, '/login'],
        ['GET', '/stock/movements', '/login', 200, 403, '/login'],
        ['GET', '/reports/omzet', '/login', 200, 403, '/login'],
        ['GET', '/exports/sales', '/login', 200, 403, '/login'],
        ['GET', '/exports/stock', '/login', 200, 403, '/login'],
        ['GET', '/restock', '/login', 200, 403, '/login'],
        ['GET', '/restock/orders', '/login', 200, 403, '/login'],
        ['GET', '/data', '/login', 200, 403, '/login'],
        ['GET', '/data/backup/latest', '/login', 404, 403, '/login'], // 404: setUp points storage at an empty folder, so no backup; DataDownloadTest downloads a real one
        ['GET', '/data/csv', '/login', 200, 403, '/login'],
    ];

    /** Owner-only Livewire components and every action they expose. */
    private const OWNER_COMPONENTS = [
        '/sales' => [SalesIndex::class, ['previousPage', 'nextPage', 'gotoPage']], // the Show component is covered in SalesListTest
        '/sales/rejected' => [RejectedSales::class, ['confirmResolve', 'resolve', 'cancel', 'previousPage', 'nextPage', 'gotoPage']],
        '/staff' => [Staff::class, ['create', 'edit', 'save', 'cancel', 'confirmDeactivate', 'deactivate', 'activate']],
        '/products' => [Products::class, ['create', 'edit', 'addUnit', 'removeUnit', 'addTier', 'removeTier', 'save', 'cancel', 'confirmRemove', 'remove', 'activate']],
        '/categories' => [Categories::class, ['create', 'edit', 'save', 'cancel', 'confirmDelete', 'delete']],
        '/suppliers' => [Suppliers::class, ['create', 'edit', 'save', 'cancel', 'confirmDelete', 'delete']],
        '/promos' => [Promos::class, ['create', 'edit', 'save', 'cancel', 'confirmEnd', 'end', 'confirmDelete', 'delete']],
        '/settings' => [Settings::class, ['save']],
        '/stock/receipts' => [Receipts::class, ['create', 'addLine', 'removeLine', 'save', 'cancel']],
        '/stock/adjustments' => [Adjustments::class, ['create', 'save', 'cancel']],
        '/stock/counts' => [StockCount::class, ['start', 'scanned', 'setCount', 'step', 'confirmFinish', 'finish', 'confirmDiscard', 'discard', 'cancel']],
        '/stock/gaps' => [StockGaps::class, ['close', 'previousPage', 'nextPage', 'gotoPage']],
        '/stock/movements' => [Movements::class, ['previousPage', 'nextPage', 'gotoPage']],
        '/reports/omzet' => [Omzet::class, []], // the year picker is a property update; OmzetReportTest covers it
        '/restock' => [Restock::class, ['refreshForecasts', 'step', 'createOrders']],
        '/restock/orders' => [SupplierOrders::class, ['select', 'setQuantity', 'confirmOrdered', 'markOrdered', 'confirmDiscard', 'discard', 'cancel']],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // An empty storage folder, so /data/backup/latest never finds this checkout's own backups.
        $this->app->useStoragePath(sys_get_temp_dir().DIRECTORY_SEPARATOR.'takar-role-matrix-empty');
    }

    public static function routeCases(): iterable
    {
        foreach (self::ROUTES as [$method, $uri, $guest, $owner, $kasir, $inactive]) {
            foreach (compact('guest', 'owner', 'kasir', 'inactive') as $who => $expected) {
                yield "$method $uri as $who" => [$method, $uri, $who, $expected];
            }
        }
    }

    #[DataProvider('routeCases')]
    public function test_each_role_gets_the_expected_answer(string $method, string $uri, string $who, int|string $expected): void
    {
        $user = match ($who) {
            'guest' => null,
            'owner' => User::factory()->owner()->create(),
            'kasir' => User::factory()->kasir()->create(),
            'inactive' => User::factory()->kasir()->inactive()->create(),
        };

        if ($user) {
            $this->actingAs($user);
        }

        $response = $this->call($method, str_replace('{sale}', '0', $uri));

        is_int($expected) ? $response->assertStatus($expected) : $response->assertRedirect($expected);
    }

    public function test_every_route_is_in_the_table(): void
    {
        $listed = array_map(fn (array $row) => $row[0].' '.$row[1], self::ROUTES);

        $missing = collect(Route::getRoutes()->getRoutes())
            // Livewire's own endpoints re-apply the page route's middleware (see the Livewire tests below).
            ->reject(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'livewire-') || str_starts_with($route->uri(), 'storage/'))
            ->map(fn (RoutingRoute $route) => $route->methods()[0].' /'.ltrim($route->uri(), '/'))
            ->diff($listed)
            ->values()
            ->all();

        $this->assertSame([], $missing, 'Add these routes to RoleMatrixTest::ROUTES.');
    }

    public static function ownerComponents(): iterable
    {
        foreach (self::OWNER_COMPONENTS as $path => [$component, $actions]) {
            yield $path => [$path, $component, $actions];
        }
    }

    #[DataProvider('ownerComponents')]
    public function test_the_component_refuses_a_kasir_on_mount_and_on_every_action(string $path, string $component, array $actions): void
    {
        $kasir = User::factory()->kasir()->create();

        Livewire::actingAs($kasir)->test($component)->assertForbidden();

        foreach ($actions as $action) {
            $testable = Livewire::actingAs(User::factory()->owner()->create())->test($component);
            $this->actingAs($kasir);

            $testable->call($action, $kasir->id)->assertForbidden();
        }
    }

    /** A Kasir holding an Owner page's snapshot still cannot call its actions over HTTP. */
    #[DataProvider('ownerComponents')]
    public function test_livewire_requests_refuse_a_kasir(string $path, string $component, array $actions): void
    {
        $owner = User::factory()->owner()->create();
        $snapshot = $this->snapshotOf($this->actingAs($owner)->get($path));

        // Control: the same request works for the Owner, so the 403s below are about the role.
        $this->callAction($snapshot, '$refresh')->assertOk();

        $this->actingAs(User::factory()->kasir()->create());

        foreach ($actions as $action) {
            $this->callAction($snapshot, $action)->assertForbidden();
        }
    }

    public function test_livewire_requests_sign_out_a_deactivated_user(): void
    {
        $owner = User::factory()->owner()->create();
        $snapshot = $this->snapshotOf($this->actingAs($owner)->get('/staff'));

        $owner->forceFill(['active' => false])->save();

        $this->callAction($snapshot, '$refresh')->assertRedirect('/login');
        $this->assertGuest();
    }

    private function snapshotOf(TestResponse $response): string
    {
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $match), 'The page has no Livewire component.');

        return html_entity_decode($match[1]);
    }

    private function callAction(string $snapshot, string $method): TestResponse
    {
        return $this->withHeaders(['X-Livewire' => '1'])->postJson(app(HandleRequests::class)->getUpdateUri(), [
            '_token' => csrf_token(),
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => (object) [],
                'calls' => [['method' => $method, 'params' => [], 'metadata' => (object) []]],
            ]],
        ]);
    }
}
