<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** DEMO-2: a demo install says so on the till and on every Owner page; a real shop never does. */
class DemoLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_installs_label_the_till_and_owner_pages(): void
    {
        config(['takar.demo' => true]);

        $this->actingAs(User::factory()->kasir()->create())->get('/pos')->assertOk()
            ->assertSee('data-demo-badge', false)->assertSeeText('Demo');
        $this->actingAs(User::factory()->owner()->create())->get('/products')->assertOk()
            ->assertSeeText('Data contoh (sintetis)');
    }

    public function test_a_real_shop_shows_no_demo_label(): void
    {
        config(['takar.demo' => false]);

        $this->actingAs(User::factory()->kasir()->create())->get('/pos')->assertOk()
            ->assertDontSee('data-demo-badge', false);
        $this->actingAs(User::factory()->owner()->create())->get('/products')->assertOk()
            ->assertDontSeeText('Data contoh (sintetis)');
    }
}
