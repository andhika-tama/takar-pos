<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AuditLog
{
    /** @param array<string, mixed> $before @param array<string, mixed> $after */
    public static function record(string $action, Model $subject, array $before, array $after): void
    {
        DB::table('audit_entries')->insert([
            'user_id' => Auth::id(),
            'action' => $action,
            'subject_type' => $subject::class,
            'subject_id' => $subject->getKey(),
            'before' => json_encode($before),
            'after' => json_encode($after),
        ]);
    }
}
