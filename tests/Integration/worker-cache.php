<?php

// Use independent PHP processes and the real file cache. All Minter calls are simulated.
use App\Http\Controllers\Dashboard\WorkerController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();
if (!$app->environment('testing') || $app->configurationIsCached()) {
    throw new RuntimeException('An uncached testing configuration is required.');
}

if (isset($argv[1])) {
    $dir = $argv[1];
    config([
        'cache.default' => 'file',
        'cache.stores.file.path' => $dir . '/cache',
        'services.dark.worker_status_url' => 'http://minter.test/status',
    ]);
    Http::fake(function () use ($dir) {
        file_put_contents($dir . '/requests', "GET\n", FILE_APPEND | LOCK_EX);
        sleep(12);
        $names = ['metadata', 'replication', 'chain'];
        return Http::response([
            'overall' => 'ok',
            'workers' => array_fill_keys($names, ['enabled' => true, 'alive' => true, 'process_state' => 'RUNNING']),
            'workload' => array_fill_keys($names, ['ready_now' => 0, 'waiting' => 0, 'failed' => 0]),
            'errors' => ['total' => 0],
            'infrastructure' => ['rpc' => ['available' => true], 'storage' => ['available' => true]],
        ]);
    });
    $request = Request::create('/dashboard/workers/api-data', 'GET', ['detail' => 'full', 'refresh' => 1]);
    $response = (new WorkerController())->apiData($request);
    exit($response->isOk() && $response->getData()->overall === 'ok' ? 0 : 1);
}

$dir = sys_get_temp_dir() . '/dashboard-cache-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$owner = new Process([PHP_BINARY, __FILE__, $dir]);
$waiter = new Process([PHP_BINARY, __FILE__, $dir]);
try {
    $owner->start();
    $deadline = microtime(true) + 5;
    while (!is_file($dir . '/requests')) {
        if (!$owner->isRunning() || microtime(true) > $deadline) {
            throw new RuntimeException('The first refresh did not reach the simulated Minter.');
        }
        usleep(20000);
    }
    // Start the competing refresh after the old ten-second lease would have expired.
    usleep(10500000);
    $waiter->start();
    if ($owner->wait() !== 0 || $waiter->wait() !== 0 || count(file($dir . '/requests')) !== 1) {
        throw new RuntimeException('Both refreshes must succeed with a single Minter request.');
    }
    echo "PASS: two concurrent refreshes, one 12-second Minter request.\n";
} finally {
    $owner->stop();
    $waiter->stop();
    File::deleteDirectory($dir);
}
