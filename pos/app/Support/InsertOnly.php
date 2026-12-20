<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Insert-only tables (plan §5): triggers refuse UPDATE, DELETE and TRUNCATE. Migrations call attach() after
 * creating such a table; dropping the table drops its trigger. Adding a nullable column stays allowed.
 */
class InsertOnly
{
    public static function createFunction(): void
    {
        // OR REPLACE: migrate:fresh drops tables, not functions.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION takar_insert_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '% is insert-only: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$
            SQL);
    }

    public static function dropFunction(): void
    {
        DB::unprepared('DROP FUNCTION takar_insert_only()');
    }

    public static function attach(string $table): void
    {
        DB::unprepared("CREATE TRIGGER {$table}_insert_only BEFORE UPDATE OR DELETE ON {$table}
            FOR EACH ROW EXECUTE FUNCTION takar_insert_only();
            CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table}
            FOR EACH STATEMENT EXECUTE FUNCTION takar_insert_only()");
    }
}
