<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** CAT-3: an Indonesian mobile number, stored as 628… digits. Used for suppliers and the Owner. */
class WhatsAppNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || self::normalize($value) === null) {
            $fail(__('Enter a mobile number such as 0812 3456 7890.'));
        }
    }

    /** A stored 628… number as people read it, "0812 3344 5566"; anything else unchanged. For display only. */
    public static function local(string $stored): string
    {
        return str_starts_with($stored, '628') ? trim(chunk_split('0'.substr($stored, 2), 4, ' ')) : $stored;
    }

    /** 08…, +62… or 62…, with or without spaces and dashes, becomes 628…; anything else is null. */
    public static function normalize(string $input): ?string
    {
        $digits = preg_replace('/^(\+?62|0)(?=8)/', '62', preg_replace('/[\s-]/', '', $input));

        return preg_match('/^628\d{8,11}$/', $digits) ? $digits : null;
    }
}
