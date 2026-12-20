<?php

namespace App\Console\Commands;

use App\Support\Backup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('takar:backup')]
#[Description('Back up the database to storage/backups, keeping the newest 14')]
class BackupDatabase extends Command
{
    /** OPS-3, D17: a pg_dump custom-format file, renamed to *.dump only once complete; the 15th removes the oldest. */
    public function handle(): int
    {
        File::ensureDirectoryExists(Backup::dir());
        $file = Backup::dir().'/takar-'.now()->format('Ymd-His').'.dump';

        $result = Backup::run('pg_dump', ['--format=custom', '--no-owner', '--no-acl', '--file='.$file.'.part']);

        if ($result->failed()) {
            File::delete($file.'.part');
            $this->error(__('Backup failed: :error', ['error' => trim($result->errorOutput())]));

            return self::FAILURE;
        }

        rename($file.'.part', $file);
        File::delete(array_slice(Backup::files(), Backup::KEEP));
        $this->info(__('Backup saved: :file', ['file' => $file]));

        return self::SUCCESS;
    }
}
