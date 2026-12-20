<?php

namespace App\Observers;

use App\Support\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Register a model with #[ObservedBy(AuditObserver::class)]. Actions: <model>.created, <model>.updated. */
class AuditObserver
{
    // Rotated or stamped by the framework on every login or save: not a business change.
    private const IGNORED = ['created_at', 'updated_at', 'remember_token'];

    public function created(Model $model): void
    {
        AuditLog::record($this->action($model, 'created'), $model, [], $this->visible($model->getAttributes()));
    }

    public function updated(Model $model): void
    {
        $changes = $model->getChanges();
        $after = $this->visible($changes);
        if (array_key_exists('password', $changes)) {
            $after['password_changed'] = true;
        }
        if ($after === []) {
            return;
        }

        $before = [];
        foreach (array_keys($this->visible($changes)) as $key) {
            $before[$key] = $model->getRawOriginal($key);
        }
        AuditLog::record($this->action($model, 'updated'), $model, $before, $after);
    }

    private function action(Model $model, string $event): string
    {
        return Str::snake(class_basename($model)).'.'.$event;
    }

    /** Drops ignored keys and the password, whose hash must never be stored. */
    private function visible(array $attributes): array
    {
        return array_diff_key($attributes, array_flip([...self::IGNORED, 'password']));
    }
}
