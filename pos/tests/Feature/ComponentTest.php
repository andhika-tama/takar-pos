<?php

namespace Tests\Feature;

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
}
