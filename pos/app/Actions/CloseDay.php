<?php

namespace App\Actions;

use App\Enums\Role;
use App\Models\DayClosing;
use App\Models\ShopSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** CLOSE-1, CLOSE-2, plan D23: lock the blind count for a business date, storing the expected cash and QRIS POS total. */
final class CloseDay
{
    /**
     * @param  ?int  $qrisMerchantTotal  the merchant-app QRIS total, when entered at closing (CLOSE-3)
     *
     * @throws ValidationException
     */
    public function handle(CarbonImmutable $date, int $openingFloat, int $countedCash, ?string $note, User $by, ?int $qrisMerchantTotal = null): DayClosing
    {
        $date = $date->toDateString();
        $today = now(ShopSetting::current()->time_zone)->toDateString();
        if ($date > $today || ($by->role !== Role::Owner && $date !== $today)) {
            throw ValidationException::withMessages(['business_date' => __('A Kasir closes today only; nobody closes a future date.')]);
        }
        if ($openingFloat < 0 || $countedCash < 0 || $qrisMerchantTotal < 0) {
            throw ValidationException::withMessages(['counted_cash' => __('Amounts cannot be negative.')]);
        }
        // shortcut: CLOSE-1 "refuses while this device has unsent sales" needs the offline outbox; add it with Tasks 29/30.

        $refused = fn () => ValidationException::withMessages(['business_date' => __('This day is already closed.')]);
        if (DayClosing::where('business_date', $date)->whereNull('reopened_at')->exists()) {
            throw $refused();
        }

        $closing = new DayClosing([
            'business_date' => $date,
            'opening_float' => $openingFloat,
            'counted_cash' => $countedCash,
            'counted_by' => $by->id,
            'closed_at' => now(),
            'note' => filled($note) ? trim($note) : null,
        ]);
        $closing->expected_cash = $closing->expectedCash();
        $closing->qris_pos_total = $closing->totals()['qris'];
        if ($qrisMerchantTotal !== null) {
            $closing->forceFill(['qris_merchant_total' => $qrisMerchantTotal, 'qris_recorded_by' => $by->id, 'qris_recorded_at' => now()]);
        }

        try {
            DB::transaction(fn () => $closing->save()); // savepoint, so a lost race leaves an outer transaction usable
        } catch (UniqueConstraintViolationException) {
            throw $refused(); // another device closed the same date a moment earlier
        }

        return $closing->refresh();
    }
}
