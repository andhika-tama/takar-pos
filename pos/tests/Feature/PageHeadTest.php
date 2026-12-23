<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** REDESIGN.md section 6: x-page-head. */
class PageHeadTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_owner_page_has_one_h1_its_tabs_and_the_current_one_marked(): void
    {
        $html = $this->pageHead('/products', '<x-page-head title="Stok" />');

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSame(7, substr_count($html, 'class="tk-tab '));
        $this->assertMatchesRegularExpression('~href="'.preg_quote(route('products'), '~').'"\s+aria-current="page"~', $html);
        $this->assertStringContainsString('href="'.route('home').'"', $html); // back on phones
    }

    public function test_a_query_tab_is_the_current_one(): void
    {
        $html = $this->pageHead('/restock?tab=jarang-laku', '<x-page-head title="Belanja" />');

        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
        $this->assertMatchesRegularExpression('~tab=jarang-laku"\s+aria-current="page"~', $html);
    }

    public function test_a_child_page_goes_back_to_its_list_and_has_no_tabs(): void
    {
        $html = $this->pageHead('/sales/1', '<x-page-head title="TRX-1" back="/sales" back-label="Riwayat" />');

        $this->assertStringNotContainsString('tk-tabs', $html);
        $this->assertStringContainsString('href="/sales"', $html);
        $this->assertStringContainsString('Riwayat', $html);
    }

    public function test_home_has_no_back_button(): void
    {
        $html = $this->pageHead('/', '<x-page-head title="Beranda" />');

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringNotContainsString('aria-label="Kembali"', $html);
    }

    public function test_a_kasir_goes_back_to_the_till_and_sees_no_tabs(): void
    {
        $html = $this->pageHead('/closing', '<x-page-head title="Tutup kasir" />', User::factory()->kasir()->create());

        $this->assertStringContainsString('href="'.route('pos').'"', $html);
        $this->assertStringNotContainsString('tk-tabs', $html);
        $this->assertStringNotContainsString('lg:hidden', $html);
    }

    public function test_a_kasir_page_has_no_owner_menus(): void
    {
        $this->actingAs(User::factory()->owner()->create())->get('/closing')
            ->assertSee('data-phone-nav', false)->assertSee('tk-side', false);
        $this->actingAs(User::factory()->kasir()->create())->get('/closing')
            ->assertOk()->assertDontSee('data-phone-nav', false)->assertDontSee('tk-side', false);
    }

    public function test_the_more_sheet_marks_the_current_destination(): void
    {
        $owner = User::factory()->owner()->create();

        foreach (['/sales/rejected' => 'sales.index', '/staff' => 'staff'] as $page => $row) {
            $html = $this->actingAs($owner)->get($page)->assertOk()->getContent();
            $sheet = substr($html, strpos($html, 'id="more-menu"'));

            $this->assertSame(1, substr_count($sheet, 'aria-current="page"'), $page);
            $this->assertMatchesRegularExpression('~href="'.preg_quote(route($row), '~').'"\s+aria-current="page"~', $sheet, $page);
        }
    }

    public function test_the_sticky_below_cost_warning_scrolls_inside_itself(): void
    {
        session()->flash('belowCost', 'Teh Pucuk');
        $html = $this->pageHead('/promos', '<x-page-head title="Promo" />');

        $this->assertMatchesRegularExpression('~<div[^>]*max-h-\[40dvh\] overflow-y-auto[^>]*tabindex="0"~', $html);
    }

    private function pageHead(string $uri, string $blade, ?User $user = null): string
    {
        $this->actingAs($user ?? User::factory()->owner()->create());
        $this->app->instance('request', Request::create($uri));

        return (string) $this->blade($blade);
    }
}
