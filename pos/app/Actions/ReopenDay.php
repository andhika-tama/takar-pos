<?php

namespace App\Actions;

use App\Enums\Role;
use App\Models\DayClosing;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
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

        DB::transaction(function () use ($c, $reason, $owner) {
            // Locked and re-read: $c may be stale if someone else reopened it meanwhile.
            $row = DayClosing::whereKey($c->getKey())->lockForUpdate()->firstOrFail();
            if ($row->reopened_at !== null) {
                throw ValidationException::withMessages(['reopen_reason' => __('This closing is already reopened.')]);
            }

            $before = $row->only('business_date', 'opening_float', 'counted_cash', 'expected_cash', 'cash_variance',
                'qris_pos_total', 'qris_merchant_total', 'qris_difference', 'counted_by', 'closed_at', 'note');
            $before['business_date'] = $row->business_date->toDateString();
            $row->forceFill(['reopened_at' => now(), 'reopened_by' => $owner->id, 'reopen_reason' => $reason])->save();
            AuditLog::record('day_closing.reopened', $row, $before, $row->only('reopened_at', 'reopened_by', 'reopen_reason'));
        });
        $c->refresh();
    }
}
