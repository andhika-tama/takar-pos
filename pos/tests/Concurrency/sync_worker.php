<?php

// One offline sale sync in its own PHP process, for SyncConcurrencyTest.
// argv: gate lock id, device id, session user id. stdin: the sync payload as JSON. stdout: the outcome as JSON.

use App\Actions\SyncOfflineSale;
use App\Models\Device;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'takar_test') {
    fwrite(STDERR, 'sync_worker runs only against takar_test.');
    exit(1);
}

[, $gate, $deviceId, $userId] = $argv;
$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$device = Device::findOrFail($deviceId);
$user = User::findOrFail($userId);

// Waits while the test holds the gate, so every worker syncs at the same moment.
DB::select('SELECT pg_advisory_lock_shared(?)', [(int) $gate]);
DB::select('SELECT pg_advisory_unlock_shared(?)', [(int) $gate]);

try {
    $result = $app->make(SyncOfflineSale::class)->handle($payload, $device, $user);
    echo json_encode(['status' => $result->status, 'sale_id' => $result->sale?->id, 'reason' => $result->reason_code]);
} catch (Throwable $e) {
    // Laravel's handler would print it and exit 0; the test must see a failed worker.
    fwrite(STDERR, (string) $e);
    exit(1);
}
