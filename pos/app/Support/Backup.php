<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/**
 * OPS-3, D17: database backups are pg_dump custom-format files in storage/backups. pg_dump writes to a ".part" name
 * that is renamed only on success, so a "*.dump" file is always complete.
 */
final class Backup
{
    public const KEEP = 14;

    public static function dir(): string
    {
        return storage_path('backups');
    }

    /** @return list<string> complete dumps, newest first */
    public static function files(): array
    {
        $files = glob(self::dir().'/*.dump') ?: [];
        usort($files, fn (string $a, string $b) => [filemtime($b), $b] <=> [filemtime($a), $a]);

        return $files;
    }

    public static function latest(): ?string
    {
        return self::files()[0] ?? null;
    }

    public static function lastSuccessfulAt(): ?CarbonImmutable
    {
        $latest = self::latest();

        return $latest ? CarbonImmutable::createFromTimestamp(filemtime($latest)) : null;
    }

    /** The dashboard and Data page warning, or null while the newest backup is under 48 hours old. */
    public static function warning(): ?string
    {
        $at = self::lastSuccessfulAt();

        return match (true) {
            $at === null => __('No backup yet.'),
            $at->lt(now()->subHours(48)) => __('More than 48 hours since the last backup.'),
            default => null,
        };
    }

    public static function binary(string $name): string
    {
        $dir = rtrim((string) config('takar.pg_bin_dir'), '/\\');

        return $dir === '' ? $name : $dir.DIRECTORY_SEPARATOR.$name;
    }

    /**
     * Runs pg_dump or pg_restore against the default connection. The password goes in PGPASSWORD, never on the command line.
     *
     * @param  list<string>  $arguments
     */
    public static function run(string $binary, array $arguments): ProcessResult
    {
        $db = DB::connection()->getConfig();

        return Process::env(['PGPASSWORD' => (string) $db['password']])->timeout(3600)->run([
            self::binary($binary),
            '--host='.$db['host'], '--port='.$db['port'], '--username='.$db['username'], '--dbname='.$db['database'],
            ...$arguments,
        ]);
    }
}
