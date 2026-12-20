<?php

// One checkout in its own PHP process, for CheckoutConcurrencyTest.
// argv: gate lock id, cashier id. stdin: the CheckoutRequest array as JSON. stdout: the outcome as JSON.

use App\Actions\Checkout;
use App\Actions\CheckoutRequest;
use App\Exceptions\CheckoutRejected;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'takar_test') {
    fwrite(STDERR, 'checkout_worker runs only against takar_test.');
    exit(1);
}

[, $gate, $cashierId] = $argv;
$request = CheckoutRequest::fromArray(json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR));
$cashier = User::findOrFail($cashierId);

// Waits while the test holds the gate, so every worker checks out at the same moment.
DB::select('SELECT pg_advisory_lock_shared(?)', [(int) $gate]);
DB::select('SELECT pg_advisory_unlock_shared(?)', [(int) $gate]);

try {
    $sale = $app->make(Checkout::class)->handle($request, $cashier);
    echo json_encode(['status' => $sale->wasRecentlyCreated ? 'created' : 'replayed', 'sale_id' => $sale->id]);
} catch (CheckoutRejected $e) {
    echo json_encode(['status' => 'rejected', 'reason' => $e->reason]);
} catch (Throwable $e) {
    // Laravel's handler would print it and exit 0; the test must see a failed worker.
    fwrite(STDERR, (string) $e);
    exit(1);
}
