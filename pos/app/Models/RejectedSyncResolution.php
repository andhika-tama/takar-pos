<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** OFF-9: the Owner handled a rejected offline sale. At most one per rejection; the rejection itself is never changed. */
#[Fillable(['rejected_sync_id', 'resolved_by', 'resolved_at', 'note'])]
class RejectedSyncResolution extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
