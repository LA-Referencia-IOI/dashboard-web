<?php

// Use a disposable MySQL database and synthetic owners. Never contact an Admin service.
use App\Models\Authority;
use App\Models\PidTransferBatch;
use App\Models\User;
use App\Services\AdminAuthorityApi;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$db = config('database.connections.mysql');
check($app->environment('testing') && !$app->configurationIsCached() && config('database.default') === 'mysql'
    && $db['host'] === '127.0.0.1' && $db['database'] === 'dashboard_pids_test'
    && empty($db['url']) && empty($db['unix_socket']), 'Use a fresh local dashboard_pids_test database.');

config(['services.dark.admin_api_url' => 'http://admin.test']);
Http::fake(function ($request) use ($argv) {
    $ark = $request['ark'];
    DB::table('lab_calls')->insert(['ark' => $ark]);
    $already = DB::table('lab_owners')->where('ark', $ark)->exists();
    if (!$already) {
        DB::table('lab_owners')->insert(['ark' => $ark, 'owner' => $request['target_authority_id']]);
    }
    if (isset($argv[1])) {
        // The parent will kill this PHP process while the receipt is in flight.
        sleep(30);
        throw new RuntimeException('Child was not interrupted.');
    }
    return Http::response([
        'ark' => $ark, 'status' => 'complete', 'already_at_destination' => $already,
        'transaction_hash' => $already ? null : str_repeat('b', 64),
    ] + $request->data());
});

$api = new AdminAuthorityApi();
if (isset($argv[1])) {
    $batch = PidTransferBatch::findOrFail($argv[1]);
    $batch->transferNext($batch->token, $api);
    exit(1);
}

check(!DB::select('SHOW TABLES'), 'Refusing a nonempty database.');
check($app->make(Kernel::class)->call('migrate') === 0, 'Migration failed.');
echo 'MySQL ' . DB::selectOne('SELECT VERSION() AS version')->version . PHP_EOL;
DB::statement('CREATE TABLE lab_owners (ark VARCHAR(255) PRIMARY KEY, owner CHAR(36))');
DB::statement('CREATE TABLE lab_calls (id INT AUTO_INCREMENT PRIMARY KEY, ark VARCHAR(255))');
$user = User::create(['name' => 'Admin', 'profile' => 0, 'email' => 'admin@example.test', 'password' => bcrypt('lab')]);
$source = Authority::create(['name' => 'Source', 'responsible' => 'Test', 'email' => 'test@example.test']);
$batch = PidTransferBatch::create([
    'user_id' => $user->id, 'source_authority_id' => $source->id, 'target_authority_id' => (string) Str::uuid(),
    'reason' => 'Recovery test', 'arks' => ['ark:12345/a', 'ark:12345/b', 'ark:12345/c'],
    'receipts' => [], 'token' => (string) Str::uuid(),
]);
$batch->transferNext($batch->token, $api);
$child = new Process([PHP_BINARY, __FILE__, (string) $batch->id]);
$child->start();
try {
    $deadline = microtime(true) + 10;
    while (DB::table('lab_owners')->count() < 2) {
        check($child->isRunning() && microtime(true) < $deadline, 'Missing second write. ' . $child->getErrorOutput());
        usleep(20000);
    }
    // A competing request loaded its token before the first process claimed the PID.
    try {
        $batch->transferNext($batch->token, $api);
        throw new RuntimeException('Duplicate claim succeeded.');
    } catch (HttpException $error) {
        check($error->getStatusCode() === 409, 'Unexpected contention result.');
    }
} finally {
    $child->stop(0, 9);
}
$batch = PidTransferBatch::current($user->id, $source->id);
check($batch->busy() && count($batch->receipts) === 1, 'Expected one receipt and one interrupted claim.');
Carbon::setTestNow(now()->addSeconds(211));
$batch->transferNext($batch->token, $api);
$batch->transferNext($batch->token, $api);
$batch->refresh();
check(array_column($batch->receipts, 'status') === ['transferred', 'already_at_destination', 'transferred'],
    'Unexpected receipts.');
check(DB::table('lab_calls')->orderBy('id')->pluck('ark')->all() === [
    'ark:12345/a', 'ark:12345/b', 'ark:12345/b', 'ark:12345/c',
], 'Unexpected PID replay.');
check(DB::table('lab_owners')->where('owner', $batch->target_authority_id)->count() === 3, 'Wrong owners.');
echo "PASS: competing request rejected, process killed after second write, 4 calls, 3 changes, 3 receipts.\n";
