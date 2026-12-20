<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ACC-6: the audit log records who changed what and when. */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function entries()
    {
        return DB::table('audit_entries')->orderBy('id')->get()->map(function ($e) {
            $e->before = json_decode($e->before, true);
            $e->after = json_decode($e->after, true);

            return $e;
        });
    }

    public function test_a_user_change_writes_one_entry_with_changed_attributes_and_actor(): void
    {
        $owner = User::factory()->owner()->create();
        $kasir = User::factory()->kasir()->create(['name' => 'Budi']);
        DB::table('audit_entries')->delete();

        $this->actingAs($owner);
        $kasir->update(['name' => 'Budi S']);

        $entries = $this->entries();
        $this->assertCount(1, $entries);
        $this->assertSame('user.updated', $entries[0]->action);
        $this->assertSame(User::class, $entries[0]->subject_type);
        $this->assertSame($kasir->id, (int) $entries[0]->subject_id);
        $this->assertSame($owner->id, (int) $entries[0]->user_id);
        $this->assertSame(['name' => 'Budi'], $entries[0]->before);
        $this->assertSame(['name' => 'Budi S'], $entries[0]->after);
    }

    public function test_creation_has_no_actor_without_a_signed_in_user_and_never_stores_the_password(): void
    {
        $user = User::factory()->create();

        $row = DB::table('audit_entries')->first();
        $this->assertSame('user.created', $row->action);
        $this->assertNull($row->user_id);
        $this->assertStringNotContainsString($user->password, json_encode($row));
        $this->assertArrayNotHasKey('password', json_decode($row->after, true));
    }

    public function test_a_password_change_is_flagged_but_the_hash_is_never_stored(): void
    {
        $user = User::factory()->create();
        DB::table('audit_entries')->delete();

        $user->update(['password' => 'new-secret-123']);

        $row = DB::table('audit_entries')->first();
        $this->assertSame(['password_changed' => true], json_decode($row->after, true));
        $this->assertStringNotContainsString($user->fresh()->password, json_encode($row));
        $this->assertStringNotContainsString('"password"', json_encode($row));
    }

    public function test_a_remember_token_only_update_writes_nothing(): void
    {
        $user = User::factory()->create();
        DB::table('audit_entries')->delete();

        $user->forceFill(['remember_token' => 'rotated'])->save();

        $this->assertSame(0, DB::table('audit_entries')->count());
    }
}
