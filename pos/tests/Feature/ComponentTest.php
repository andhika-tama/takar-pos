<?php

namespace Tests\Feature;

use App\Models\Product;
use Tests\TestCase;

class ComponentTest extends TestCase
{
    public function test_stat_is_a_description_list_with_an_optional_small_line(): void
    {
        $this->blade('<x-stat label="Omzet" value="Rp1.000" hero>rata-rata</x-stat>')
            ->assertSeeInOrder(['<dl', 'tk-stat--hero', '<dt', 'Omzet', '<dd', 'Rp1.000', 'tk-stat__delta', 'rata-rata'], false);

        $this->blade('<x-stat label="Omzet" value="Rp1.000" />')
            ->assertDontSee('tk-stat--hero', false)->assertDontSee('tk-stat__delta', false);
    }

    public function test_banner_takes_its_tone_and_only_danger_is_an_alert(): void
    {
        $this->blade('<x-banner tone="danger">Ditolak</x-banner>')
            ->assertSee('tk-banner--danger', false)->assertSee('role="alert"', false)->assertSee('<svg', false)->assertSee('Ditolak');

        $this->blade('<x-banner tone="warning">Menipis</x-banner>')
            ->assertSee('tk-banner--warning', false)->assertDontSee('role="alert"', false);

        $this->blade('<x-banner>Info</x-banner>')->assertSee('tk-banner--neutral', false);
    }

    public function test_empty_shows_the_icon_title_and_slot(): void
    {
        $this->blade('<x-empty icon="search" title="Kosong"><button type="button">Scan</button></x-empty>')
            ->assertSeeInOrder(['tk-empty', 'tk-empty__icon', '<svg', 'Kosong', '<button'], false);
    }

    public function test_field_shows_hint_and_error_together_and_describes_the_input_with_both(): void
    {
        $this->withViewErrors(['price' => 'Harus diisi'])->blade('<x-field name="price" label="Harga" hint="Tanpa titik" />')
            ->assertSee('aria-describedby="price-hint price-error"', false)->assertSee('Tanpa titik')->assertSee('Harus diisi');
    }

    public function test_low_stock_badge_says_habis_at_zero(): void
    {
        $this->blade('<x-low-stock-badge :product="$product" />', ['product' => (new Product)->forceFill(['stock_on_hand' => 0, 'low_stock_threshold' => 5])])
            ->assertSee('tk-badge--danger', false)->assertSee('Habis');
    }
}
