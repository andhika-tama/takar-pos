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
        $this->assertSame(7, substr_count($html, 'class="tk-tab"'));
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

    private function pageHead(string $uri, string $blade, ?User $user = null): string
    {
        $this->actingAs($user ?? User::factory()->owner()->create());
        $this->app->instance('request', Request::create($uri));

        return (string) $this->blade($blade);
    }
}
