<?php

// One promo save in its own PHP process, for PromoSaveConcurrencyTest.
// argv: gate lock id, owner id. stdin: the SavePromo data as JSON (times as ISO 8601). stdout: saved or refused.

use App\Actions\SavePromo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'takar_test') {
    fwrite(STDERR, 'promo_save_worker runs only against takar_test.');
    exit(1);
}

[, $gate, $ownerId] = $argv;
$data = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$data['starts_at'] = CarbonImmutable::parse($data['starts_at']);
$data['ends_at'] = CarbonImmutable::parse($data['ends_at']);
$owner = User::findOrFail($ownerId);

// Waits while the test holds the gate, so both workers save at the same moment.
DB::select('SELECT pg_advisory_lock_shared(?)', [(int) $gate]);
DB::select('SELECT pg_advisory_unlock_shared(?)', [(int) $gate]);

try {
    $app->make(SavePromo::class)->handle($owner, $data);
    echo 'saved';
} catch (ValidationException) {
    echo 'refused';
} catch (Throwable $e) {
    fwrite(STDERR, (string) $e);
    exit(1);
}
