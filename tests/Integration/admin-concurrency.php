<?php

// Run explicitly against a fresh, disposable MySQL 8 instance. See docs/development.md.
use App\Enums\UserType;
use App\Models\Authority;
use App\Models\PidTransferBatch;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

// An uncaught assertion must fail the CLI process, even with Laravel's exception renderer.
restore_exception_handler();

$db = config('database.connections.mysql');
if (!$app->environment('testing') || config('database.default') !== 'mysql'
    || $db['host'] !== '127.0.0.1' || $db['database'] !== 'dashboard_roles_test'
    || !empty($db['url']) || !empty($db['unix_socket']) || $app->configurationIsCached()) {
    throw new RuntimeException('Use an uncached testing configuration and local dashboard_roles_test.');
}

function submit(string $action, int $actor, int $target): int
{
    Auth::setUser(User::findOrFail($actor));
    $user = User::findOrFail($target);
    $headers = ['HTTP_ACCEPT' => 'application/json'];
    if ($action === 'prepare') {
        $source = Authority::firstOrFail();
        $request = Request::create("/dashboard/authority/$source->id/transfer-pids", 'POST', [
            'arks' => ['ark:12345/a'], 'reason' => 'Lab', 'target_authority_id' => (string) Str::uuid(),
        ], [], [], $headers);
        $redirect = route('authorities.pids', $source);
    } else {
        $delete = $action === 'delete';
        $path = $delete ? "/dashboard/user/destroy/$target" : "/dashboard/user/$target";
        $request = Request::create($path, $delete ? 'DELETE' : 'PUT', [
            'name' => $user->name, 'email' => $user->email, 'profile' => UserType::Operator,
        ], [], [], $headers);
        $redirect = route('users.index');
    }
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    if ($response->isRedirect() && $response->headers->get('Location') !== $redirect) {
        throw new RuntimeException('Unexpected redirect.');
    }
    return $response->getStatusCode();
}

if (isset($argv[1])) {
    echo submit($argv[1], $argv[2], $argv[3]);
    exit;
}

// Keep the transaction open until MySQL confirms all competing requests are waiting.
// A sleep alone could make two sequential requests look like a concurrency test.
function waitForRequests(array $children): void
{
    $deadline = microtime(true) + 10;
    do {
        foreach ($children as $child) {
            if (!$child->isRunning()) {
                throw new RuntimeException('Request ended before locking: ' . $child->getOutput());
            }
        }
        $waiting = DB::selectOne('SELECT COUNT(DISTINCT REQUESTING_THREAD_ID) AS n
            FROM performance_schema.data_lock_waits WHERE BLOCKING_THREAD_ID = PS_CURRENT_THREAD_ID()');
        if ((int) $waiting->n === count($children)) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Expected row lock waits were not observed.');
}

if (DB::select('SHOW TABLES') || $app->make(ConsoleKernel::class)->call('migrate') !== 0) {
    throw new RuntimeException('An empty database and successful migrations are required.');
}
$server = DB::selectOne('SELECT VERSION() AS version, @@transaction_isolation AS isolation_level');
printf("MySQL %s, %s, PHP %s\n", $server->version, $server->isolation_level, PHP_VERSION);

$cases = [['delete', 'delete'], ['delete', 'demote'], ['demote', 'delete'], ['demote', 'demote']];
foreach ($cases as $actions) {
    $ids = [];
    foreach (['alice', 'bob'] as $name) {
        $ids[] = User::create([
            'name' => $name, 'email' => "$name@example.test",
            'password' => bcrypt(bin2hex(random_bytes(16))), 'profile' => UserType::Administrator,
        ])->id;
    }
    $children = [];
    try {
        DB::transaction(function () use ($ids, $actions, &$children) {
            User::orderBy('id')->lockForUpdate()->get();
            foreach ($actions as $i => $action) {
                $child = new Process([PHP_BINARY, __FILE__, $action, $ids[$i], $ids[1 - $i]]);
                $child->start();
                $children[] = $child;
            }
            waitForRequests($children);
        });
        $statuses = [];
        foreach ($children as $child) {
            if ($child->wait() !== 0) {
                throw new RuntimeException($child->getErrorOutput());
            }
            $statuses[] = trim($child->getOutput());
        }
        $winner = array_search('302', $statuses, true);
        $admins = User::where('profile', UserType::Administrator)->pluck('id')->all();
        printf("%s/%s: 2 waiters, HTTP %s, %d administrator(s)\n",
            $actions[0], $actions[1], implode('/', $statuses), count($admins));
        if ($winner === false || $statuses[1 - $winner] !== '403' || $admins !== [$ids[$winner]]) {
            throw new RuntimeException('Expected exactly one successful administrator change.');
        }
        $target = User::find($ids[1 - $winner]);
        $expectedProfile = $actions[$winner] === 'delete' ? null : UserType::Operator;
        if (($target->profile ?? null) !== $expectedProfile) {
            throw new RuntimeException('Target did not match the successful action.');
        }
    } finally {
        foreach ($children as $child) {
            $child->stop();
        }
    }
    User::whereKey($ids)->delete();
}

Authority::create(['name' => 'Source', 'email' => 'lab@example.test', 'responsible' => 'Test']);
$manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test',
    'password' => bcrypt('test'), 'profile' => UserType::Administrator]);

// Retain the winning request's real locks until its competitor has passed the
// middleware and reached the database. Test both commit orders deterministically.
foreach (['delete', 'demote'] as $action) {
    foreach ([true, false] as $prepareFirst) {
        $owner = User::create(['name' => 'Owner', 'email' => uniqid() . '@example.test',
            'password' => bcrypt('test'), 'profile' => UserType::Administrator]);
        $prepare = ['prepare', $owner->id, $owner->id];
        $change = [$action, $manager->id, $owner->id];
        [$first, $second] = $prepareFirst ? [$prepare, $change] : [$change, $prepare];
        $child = new Process(array_merge([PHP_BINARY, __FILE__], $second));
        try {
            DB::transaction(function () use ($first, $child) {
                if (submit(...$first) !== 302) {
                    throw new RuntimeException('First request failed.');
                }
                $child->start();
                waitForRequests([$child]);
            });
            $expected = $prepareFirst ? '422' : '403';
            if ($child->wait() !== 0 || trim($child->getOutput()) !== $expected) {
                throw new RuntimeException('Unexpected competing result. ' . $child->getOutput() . $child->getErrorOutput());
            }
            $pending = PidTransferBatch::where('user_id', $owner->id)->count();
            $stillAdmin = ($owner->fresh()->profile ?? null) === UserType::Administrator;
            if ($pending !== (int) $prepareFirst || $stillAdmin !== $prepareFirst) {
                throw new RuntimeException('Unexpected PID batch or owner state.');
            }
            echo "$first[0]/$second[0]: 1 waiter, HTTP 302/$expected, $pending pending\n";
        } finally {
            $child->stop();
        }
    }
}
echo "PASS: concurrent administrator changes and PID preparation.\n";
