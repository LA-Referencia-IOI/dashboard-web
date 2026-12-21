<?php

// Run explicitly against a fresh, disposable MySQL 8 instance. See docs/development.md.
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

// Each child authenticates as one administrator and targets the other.
if (isset($argv[1])) {
    [, $action, $actor, $target] = $argv;
    Auth::setUser(User::findOrFail($actor));
    $user = User::findOrFail($target);
    $delete = $action === 'delete';
    $path = $delete ? "/dashboard/user/destroy/$target" : "/dashboard/user/$target";
    $request = Request::create($path, $delete ? 'DELETE' : 'PUT', [
        'name' => $user->name, 'email' => $user->email, 'profile' => UserType::Operator,
    ], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $kernel = $app->make(Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    if ($response->isRedirect() && $response->headers->get('Location') !== route('users.index')) {
        throw new RuntimeException('Unexpected redirect.');
    }
    echo $response->getStatusCode();
    exit;
}

// Hold the two rows until MySQL confirms both independent requests are waiting.
// A sleep alone could make two sequential requests look like a concurrency test.
function waitForBothRequests(array $children): void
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
        if ((int) $waiting->n === 2) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Two concurrent row lock waits were not observed.');
}

if (Schema::hasTable('users')) {
    throw new RuntimeException('Refusing to use a pre-existing users table.');
}
require database_path('migrations/2014_10_12_000000_create_users_table.php');
(new CreateUsersTable())->up();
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
            waitForBothRequests($children);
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
echo "PASS: all four administrator races completed.\n";
