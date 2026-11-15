<?php

namespace Tests\Unit;

use App\Rules\WhatsAppNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** CAT-3: WhatsApp numbers are stored as 62… digits. */
class WhatsAppNumberTest extends TestCase
{
    public static function numbers(): iterable
    {
        yield 'local 08' => ['081234567890', '6281234567890'];
        yield 'spaces and dashes' => ['0812-3456 7890', '6281234567890'];
        yield 'plus 62' => ['+62 812 3456 7890', '6281234567890'];
        yield 'already 62' => ['6281234567890', '6281234567890'];
        yield 'short mobile' => ['08123456789', '628123456789'];
        yield 'too short' => ['0812345', null];
        yield 'too long' => ['0812345678901234', null];
        yield 'letters' => ['0812abc67890', null];
        yield 'other country' => ['+14155552671', null];
        yield 'landline' => ['0215551234', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_normalised_to_62_digits_or_refused(string $input, ?string $expected): void
    {
        $this->assertSame($expected, WhatsAppNumber::normalize($input));
    }
}
