<?php

namespace Tests\Unit;

use App\Support\Pricing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PricingTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function cases(): array
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/pricing-cases.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_combine(array_column($cases, 'name'), array_map(fn ($c) => [$c], $cases));
    }

    #[DataProvider('cases')]
    public function test_shared_case(array $case): void
    {
        if (isset($case['error'])) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage($case['error']);
        }

        $priced = Pricing::price($case['lines'], $case['transaction_discount'], $case['tax_bp']);

        $this->assertSame($case['expected'] ?? null, $priced->toArray());
    }
}
