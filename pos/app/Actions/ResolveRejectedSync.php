<?php

namespace App\Actions;

use App\Models\RejectedSync;
use App\Models\RejectedSyncResolution;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** OFF-9: the Owner marks a rejected offline sale as handled, with an optional note; audited. The rejection stays as evidence. */
final class ResolveRejectedSync
{
    /** @throws AuthorizationException|ValidationException Not an Owner, note too long or already handled; nothing changed. */
    public function handle(RejectedSync $rejected, ?string $note, User $owner): RejectedSyncResolution
    {
        if (! Gate::forUser($owner)->allows('owner')) {
            throw new AuthorizationException(__('Only the Owner can mark a rejected sale as handled.'));
        }
        $note = trim((string) $note) ?: null;
        if ($note !== null && mb_strlen($note) > 200) {
            throw ValidationException::withMessages(['note' => __('validation.max.string', ['attribute' => __('Note'), 'max' => 200])]);
        }

        try {
            return DB::transaction(function () use ($rejected, $note, $owner) {
                $resolution = RejectedSyncResolution::create([
                    'rejected_sync_id' => $rejected->id, 'resolved_by' => $owner->id, 'resolved_at' => now(), 'note' => $note,
                ]);
                AuditLog::record('rejected_sync.resolved', $rejected, [], ['note' => $note]);

                return $resolution;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['note' => __('This rejected sale is already handled.')]);
        }
    }
}
