<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Pdo\Pgsql;

/** DATA-1, D25: every table as CSV through PostgreSQL COPY, one file per table in a ZIP. */
final class ExportCsv
{
    /** Never exported: password hashes, and tokens that would let the file's holder sign in (session ids are bearer tokens). */
    private const LEFT_OUT = ['users' => ['password', 'remember_token'], 'sessions' => ['id', 'payload']];

    /** Writes the ZIP to a temporary file and returns its path; the caller deletes it. */
    public static function zip(): string
    {
        /** @var Pgsql $pdo */
        $pdo = DB::connection()->getPdo();
        $columns = collect(DB::select("SELECT table_name, column_name FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name IN (SELECT tablename FROM pg_tables WHERE schemaname = 'public')
            ORDER BY table_name, ordinal_position"))->groupBy('table_name');

        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'takar-csv-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($dir);
        $path = $dir.'.zip';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        foreach ($columns as $table => $rows) {
            $kept = array_diff(array_column($rows->all(), 'column_name'), self::LEFT_OUT[$table] ?? []);
            $select = implode(', ', array_map([$pdo, 'escapeIdentifier'], $kept));
            // copyToFile streams to disk but only writes text format; the trailing "--" comments out the text-format
            // options it appends, so the server sends real CSV.
            $pdo->copyToFile("(SELECT $select FROM {$pdo->escapeIdentifier($table)}) TO STDOUT WITH (FORMAT csv, HEADER true) --", "$dir/$table.csv");
            $zip->addFile("$dir/$table.csv", "$table.csv");
        }

        $zip->close(); // reads the CSV files, so they are deleted only after this
        File::deleteDirectory($dir);

        return $path;
    }
}
