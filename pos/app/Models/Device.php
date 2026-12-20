<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A till (browser) that registered itself. The id is a uuid made on the device. */
#[Fillable(['id', 'user_id', 'label', 'last_seen_at'])]
class Device extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    /**
     * Registers the device, or touches a known one (user and last_seen_at; label only when one is given).
     * wasRecentlyCreated tells which. Two tabs registering at once never collide: the insert is ON CONFLICT DO NOTHING.
     */
    public static function touchFor(string $id, User $u, ?string $label = null): self
    {
        $id = strtolower($id);
        $now = now();
        $created = static::query()->insertOrIgnore([
            'id' => $id,
            'user_id' => $u->id,
            'label' => $label ?? __('Device :code', ['code' => strtoupper(substr($id, 0, 4))]),
            'last_seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]) > 0;

        $device = static::findOrFail($id);
        if (! $created) {
            $device->update(['user_id' => $u->id, 'label' => $label ?? $device->label, 'last_seen_at' => $now]);
        }
        $device->wasRecentlyCreated = $created;

        return $device;
    }
}
