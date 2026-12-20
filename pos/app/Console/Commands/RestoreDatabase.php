<?php

namespace App\Console\Commands;

use App\Support\Backup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('takar:restore {file : A backup file, or its name in storage/backups} {--force : Replace a database that already has products or sales}')]
#[Description('Restore a backup made by takar:backup into this database')]
class RestoreDatabase extends Command
{
    /** DATA-2: restores into an empty install (a fresh one may already be migrated and seeded); data already there needs --force. */
    public function handle(): int
    {
        $file = $this->argument('file');
        $file = is_file($file) ? $file : Backup::dir().'/'.$file;

        if (! is_file($file)) {
            $this->error(__('Backup file not found: :file', ['file' => $this->argument('file')]));

            return self::FAILURE;
        }

        $hasData = fn (string $table) => Schema::hasTable($table) && DB::table($table)->exists();
        if (! $this->option('force') && ($hasData('products') || $hasData('sales'))) {
            $this->error(__('The database already has products or sales.').' '.__('Restore into an empty install, or add --force to replace everything in it.'));

            return self::FAILURE;
        }

        // --clean drops what a fresh install's migrations made; one transaction, so a failed restore changes nothing.
        $result = Backup::run('pg_restore', ['--clean', '--if-exists', '--no-owner', '--no-acl', '--single-transaction', $file]);

        if ($result->failed()) {
            $this->error(__('Restore failed: :error', ['error' => trim($result->errorOutput())]));

            return self::FAILURE;
        }

        $this->info(__('Backup restored. Run php artisan stock:verify to check the stock ledger.'));

        return self::SUCCESS;
    }
}
