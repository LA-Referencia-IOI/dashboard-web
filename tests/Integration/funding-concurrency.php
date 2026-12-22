<?php

// Use a disposable local database. A fake upstream records each submission
// independently of the Dashboard's ledger so even a crashed sender is counted.
use App\Models\Authority;
use App\Models\User;
use App\Models\WalletTransfer;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
restore_exception_handler();

$db = config('database.connections.mysql');
if (!$app->environment('testing') || config('database.default') !== 'mysql'
    || $db['host'] !== '127.0.0.1' || $db['database'] !== 'dashboard_funding_test'
    || !empty($db['url']) || !empty($db['unix_socket']) || $app->configurationIsCached()) {
    throw new RuntimeException('Use an uncached testing configuration and local dashboard_funding_test.');
}

function submitOrder(string $order): int
{
    Auth::setUser(User::firstOrFail());
    $authority = Authority::firstOrFail();
    $request = Request::create("/dashboard/authority/$authority->id/fund", 'POST',
        ['request_id' => $order, 'amount' => '0.05'], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response->getStatusCode();
}

config(['services.dark.admin_api_url' => 'http://admin.test']);
Http::fake(function ($request) use ($argv) {
    if ($request->method() !== 'POST' || $request->data() !== ['amount_eth' => 0.05]) {
        throw new RuntimeException('Unexpected upstream request.');
    }
    DB::table('lab_calls')->insert(['released' => false]);
    if (isset($argv[1])) {
        $deadline = microtime(true) + 10;
        while (!DB::table('lab_calls')->where('released', true)->exists()) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Missing release from test coordinator.');
            }
            usleep(20000);
        }
    }
    return Http::response(['status' => 'success', 'transaction_hash' => str_repeat('a', 64)]);
});

if (isset($argv[1])) {
    exit(submitOrder($argv[1]) === 200 ? 0 : 1);
}
if (DB::select('SHOW TABLES') || $app->make(ConsoleKernel::class)->call('migrate') !== 0) {
    throw new RuntimeException('An empty database and successful migrations are required.');
}
DB::statement('CREATE TABLE lab_calls (id INT AUTO_INCREMENT PRIMARY KEY, released BOOLEAN)');
User::create(['profile' => 0, 'name' => 'Admin', 'email' => 'admin@example.test', 'password' => bcrypt('test')]);
Authority::create(['name' => 'Lab', 'email' => 'lab@example.test', 'responsible' => 'Test', 'status' => 'active']);

foreach ([false, true] as $interrupt) {
    DB::table('lab_calls')->delete();
    $order = (string) Str::uuid();
    $child = new Process([PHP_BINARY, __FILE__, $order]);
    $child->start();
    try {
        $deadline = microtime(true) + 10;
        while (!DB::table('lab_calls')->exists()) {
            if (!$child->isRunning() || microtime(true) > $deadline) {
                throw new RuntimeException('First submission missing. ' . $child->getErrorOutput());
            }
            usleep(20000);
        }
        if (submitOrder($order) !== 409) {
            throw new RuntimeException('Concurrent submission was not blocked.');
        }
        if ($interrupt) {
            $child->stop(0, 9);
        } else {
            DB::table('lab_calls')->update(['released' => true]);
            if ($child->wait() !== 0) {
                throw new RuntimeException('First submission failed. ' . $child->getErrorOutput());
            }
        }
        $status = submitOrder($order);
        if ($status !== ($interrupt ? 409 : 200) || DB::table('lab_calls')->count() !== 1
            || WalletTransfer::whereNotNull('tx_hash')->count() !== 1) {
            throw new RuntimeException('Unexpected replay or confirmed receipt count.');
        }
        printf("PASS: %s, concurrent HTTP 409, replay HTTP %d, one Admin call.\n",
            $interrupt ? 'sender killed' : 'receipt saved', $status);
    } finally {
        $child->stop();
    }
}
