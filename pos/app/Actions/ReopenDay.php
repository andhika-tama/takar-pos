<?php

namespace App\Actions;

use App\Enums\Role;
use App\Models\DayClosing;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/** CLOSE-5, ACC-6: only the Owner reopens a closing, with a reason. The row is kept; a new count inserts a new row. */
final class ReopenDay
{
    /** @throws AuthorizationException|ValidationException */
    public function handle(DayClosing $c, string $reason, User $owner): void
    {
        if ($owner->role !== Role::Owner) {
            throw new AuthorizationException(__('Only the Owner can reopen a closing.'));
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reopen_reason' => __('Write why the closing is reopened.')]);
        }
        if ($c->reopened_at !== null) {
            throw ValidationException::withMessages(['reopen_reason' => __('This closing is already reopened.')]);
        }

        $before = $c->only('business_date', 'opening_float', 'counted_cash', 'expected_cash', 'cash_variance',
            'qris_pos_total', 'qris_merchant_total', 'qris_difference', 'counted_by', 'closed_at', 'note');
        $before['business_date'] = $c->business_date->toDateString();
        $c->forceFill(['reopened_at' => now(), 'reopened_by' => $owner->id, 'reopen_reason' => $reason])->save();
        AuditLog::record('day_closing.reopened', $c, $before, $c->only('reopened_at', 'reopened_by', 'reopen_reason'));
    }
}
