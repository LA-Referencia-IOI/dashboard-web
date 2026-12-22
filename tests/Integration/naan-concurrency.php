<?php

// Run only on a fresh local MySQL database. See docs/development.md.
use App\Enums\UserType;
use App\Models\Authority;
use App\Models\Naan;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
restore_exception_handler();

$db = config('database.connections.mysql');
if (!$app->environment('testing') || config('database.default') !== 'mysql'
    || $db['host'] !== '127.0.0.1' || $db['database'] !== 'dashboard_naans_test'
    || !empty($db['url']) || !empty($db['unix_socket']) || $app->configurationIsCached()) {
    throw new RuntimeException('Use an uncached testing configuration and local dashboard_naans_test.');
}

function submitRequest(string $action, int $actor, string $authority, Naan $naan): int
{
    Auth::setUser(User::findOrFail($actor));
    if ($action === 'link') {
        $path = "/dashboard/authority/$authority/authorize-naan";
        $method = 'POST';
        $fields = ['naan' => $naan->naan];
    } elseif ($action === 'delete') {
        $path = "/dashboard/naan/destroy/$naan->id";
        $method = 'DELETE';
        $fields = [];
    } else {
        $path = "/dashboard/naan/$naan->id";
        $method = 'PUT';
        $fields = [
            'naan' => $action === 'renumber' ? '9' . $naan->naan : $naan->naan,
            'organization_name' => 'Updated', 'contact_email' => 'updated@example.test',
        ];
    }

    $request = Request::create($path, $method, $fields, [], [], ['HTTP_ACCEPT' => 'application/json']);
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    if ($response->isRedirect() && $response->headers->get('Location') !== route('naans.index')) {
        throw new RuntimeException('Unexpected redirect.');
    }
    return $response->getStatusCode();
}

// Only the local link is under test. Admin reports an existing permission.
config(['services.dark.admin_api_url' => 'http://admin.test']);
Http::fake(function ($request) {
    if ($request->method() !== 'GET') {
        throw new RuntimeException('Unexpected Admin write.');
    }
    return Http::response(['uuid' => basename($request->url()), 'naans' => Naan::pluck('naan')->all()]);
});

if (isset($argv[1])) {
    [, $action, $actor, $authority, $id] = $argv;
    echo submitRequest($action, $actor, $authority, Naan::findOrFail($id));
    exit;
}

if (DB::select('SHOW TABLES')) {
    throw new RuntimeException('Refusing to use a nonempty database.');
}
if ($app->make(ConsoleKernel::class)->call('migrate') !== 0) {
    throw new RuntimeException('Migration failed.');
}
$server = DB::selectOne('SELECT VERSION() AS version, @@transaction_isolation AS isolation_level');
printf("MySQL %s, %s, PHP %s\n", $server->version, $server->isolation_level, PHP_VERSION);

$authority = Authority::create(['name' => 'Lab', 'responsible' => 'Test', 'email' => 'lab@example.test']);
$users = [];
foreach (['first', 'second'] as $name) {
    $users[] = User::create([
        'profile' => UserType::Administrator, 'name' => $name, 'email' => "$name@example.test",
        'password' => bcrypt(bin2hex(random_bytes(16))),
    ]);
}

// Pause the first handler immediately after its real SELECT FOR UPDATE.
// No outer transaction changes the isolation or timing of the normal reads.
$contender = null;
$observed = false;
DB::listen(function ($query) use (&$contender, &$observed) {
    if (!$contender || $contender->isStarted() || !preg_match('/from `naans` .*for update/i', $query->sql)) {
        return;
    }
    $contender->start();
    $deadline = microtime(true) + 10;
    do {
        $wait = DB::selectOne("SELECT 1 AS waiting
            FROM performance_schema.data_lock_waits w
            JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
            WHERE w.BLOCKING_THREAD_ID = PS_CURRENT_THREAD_ID()
              AND l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = 'naans'
              AND l.INDEX_NAME = 'PRIMARY' AND l.LOCK_TYPE = 'RECORD' LIMIT 1");
        if ($wait) {
            $observed = true;
            return;
        }
        usleep(20000);
    } while ($contender->isRunning() && microtime(true) < $deadline);
    throw new RuntimeException('Missing InnoDB lock wait. ' . $contender->getErrorOutput());
});

$cases = [
    ['link', 'delete', 200, 422],
    ['delete', 'link', 302, 409],
    ['link', 'renumber', 200, 422],
    ['renumber', 'link', 302, 409],
    ['link', 'edit', 200, 302],
    ['edit', 'link', 302, 200],
];
foreach ($cases as $index => [$first, $second, $expectedFirst, $expectedSecond]) {
    $number = sprintf('01%03d', $index);
    $naan = Naan::create(['naan' => $number, 'organization_name' => 'Original']);
    $contender = new Process([PHP_BINARY, __FILE__, $second, $users[1]->id, $authority->id, $naan->id]);
    $observed = false;
    try {
        $status = submitRequest($first, $users[0]->id, $authority->id, $naan);
        if (!$observed || $contender->wait() !== 0) {
            throw new RuntimeException("Missing lock wait or failed request for $first/$second. " . $contender->getErrorOutput());
        }
        $other = trim($contender->getOutput());
        if ($status !== $expectedFirst || $other !== (string) $expectedSecond) {
            throw new RuntimeException("Unexpected HTTP results for $first/$second: $status/$other");
        }
    } finally {
        $contender->stop();
        $contender = null;
    }

    $row = Naan::find($naan->id);
    $links = DB::table('authority_naan')->where('naan_id', $naan->id)->pluck('authority_id')->all();
    $expectedLinks = in_array($first, ['link', 'edit'], true) ? [$authority->id] : [];
    $expectedNumber = $first === 'renumber' ? '9' . $number : $number;
    $edited = $first === 'renumber' || in_array('edit', [$first, $second], true);
    if ($first === 'delete') {
        $rowMatches = $row === null;
    } else {
        $rowMatches = $row && $row->naan === $expectedNumber
            && $row->organization_name === ($edited ? 'Updated' : 'Original')
            && $row->contact_email === ($edited ? 'updated@example.test' : null);
    }
    if (!$rowMatches || $links !== $expectedLinks) {
        throw new RuntimeException("Unexpected registry state for $first/$second.");
    }
    printf("%s/%s: InnoDB wait, HTTP %d/%s, %d link(s)\n", $first, $second, $status, $other, count($links));
}
echo "PASS: all six NAAN races completed.\n";
