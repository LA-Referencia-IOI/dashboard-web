# Dashboard development

For the complete local platform and initial login, follow
[developer onboarding](https://github.com/LA-Referencia-IOI/dark-deployer/blob/main/docs/developer-onboarding.md).
The managed deployment mounts a **staged committed snapshot**, not your original
component checkout. Editing `components/dashboard-web` does not automatically
change the running Dashboard.

## Dependencies and assets

Work from this component directory. Match the deployed PHP 8.0 runtime where
possible and use Composer with the committed `composer.lock`. Install the PHP
extensions required by Composer, including PDO MySQL for the application and
PDO SQLite for the isolated database tests. Use Node.js with the built-in
test runner for the JavaScript tests. No npm install or formatting plugin is required.

```bash
php --version
composer install
node --test tests/Integration/*.cjs
```

Use the locked PHP dependencies. The deployment migration container uses
`--no-dev`, while local development needs the test dependencies. Check
`composer check-platform-reqs --lock --no-dev` on the target runtime.
The current lock includes `laminas/laminas-code` 4.7.1, which requires
PHP >= 7.4 and < 8.2. Passing tests with an existing vendor directory on
PHP 8.3 does not establish clean installation support for that version.

### Static assets

There is no Laravel Mix build step. Commit changes to the served files in
`public/assets` and update their references in Blade. AdminLTE loads the
versioned minified files under `public/vendor` directly. Bootstrap's bundle
includes Popper. Keep referenced fonts, source maps and license notices
with the assets. The documentation page uses its own styles.

Test both sign-in and authenticated pages behind the gateway prefix.
The asset regression test checks local URLs in rendered HTML against
nonempty files in the staged tree. Deploy changes through dark-deployer.

## Separate local application

Create a local `.env` from `.env.example`, replace its sample `APP_KEY` using
`php artisan key:generate`, and set `APP_URL=http://127.0.0.1:8081`. The example
contains historical service URLs and example wallet material: they are not the
configuration of your new lab. Set all upstream URLs to endpoints reachable from
the PHP process. Container DNS names only work inside the deployment network;
host localhost ports work only when explicitly published. Do not copy an admin
blockchain private key into a browser/client integration.

Provision a separate MySQL 8.0 development database and configure `DB_HOST`,
`DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` for it. Then:

```bash
php artisan config:clear
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8081
```

Use a separate development database. Migrations create no accounts.
Use the deployer for a login-enabled lab. The isolated first-login tests
create their own disposable database and temporary password. Set upstream Admin,
Minter, Resolver and Store URLs using the variables in the README. For full
integration without publishing private APIs, run the PHP development process on
the lab Docker network, with separate database/configuration and port 8081.
The deployed Dashboard already provides a working reference through `/admin/`.

## Tests

`phpunit.xml` selects the testing application environment but does not select an
isolated database. Create `.env.testing` with a separate application key and
explicit test database settings before running tests. Feature tests can migrate
or reset their database. For SQLite-capable tests, a typical configuration is:

```dotenv
APP_ENV=testing
APP_KEY=REPLACE_WITH_A_SEPARATE_GENERATED_LARAVEL_KEY
DB_CONNECTION=sqlite
DB_DATABASE=:memory:
CACHE_DRIVER=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync
```

Use a disposable MySQL test database for tests that require MySQL-specific
behavior. Clear cached configuration, then run:

```bash
php artisan config:clear
php artisan test
```

Run the shared Dashboard script, ARK, PID transfer, Liveness and worker view tests with Node 18 or later.
The PHP integration check
uses two local CLI processes, a temporary file cache and a simulated 12-second
Minter request. It requires the uncached testing configuration above.

```bash
node --test tests/Integration/*.cjs
APP_ENV=testing php tests/Integration/worker-cache.php
```

Keep end-to-end exercises that create authorities, authorize NAANs or mint
ARKs outside the Dashboard. Use a separate test client and an isolated lab
with explicit test credentials. The Dashboard has no web test runner.

### Concurrent administrator changes on MySQL

Run [the standalone concurrency test](../tests/Integration/admin-concurrency.php)
from the component root, separately from PHPUnit. Use a disposable MySQL 8.0.46
instance with InnoDB and Performance Schema enabled, an empty database named
`dashboard_roles_test` and an uncached testing checkout. The local test user
needs access to that database and read access to
`performance_schema.data_lock_waits`. PHP needs PDO MySQL and `proc_open`.
Set `DB_USERNAME` and `DB_PASSWORD` in the lab environment. Leave
`DB_SOCKET` and `DATABASE_URL` unset.

```bash
export APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=dashboard_roles_test
export CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
php tests/Integration/admin-concurrency.php
```

The test requires an empty database and runs all Dashboard migrations. Discard the
test database after each run. Two PHP processes use separate MySQL connections
and submit requests through Laravel's HTTP kernel with synthetic signed-in users.
A coordinator holds both rows until InnoDB reports two distinct waiting threads.
A timeout, unexpected redirect, missing wait, incorrect account state or missing
403 fails the test. Additional cases race batch preparation against account
deletion and demotion. The coordinator keeps the first request's transaction open until the
competing request passes middleware and waits for the account lock. The test
checks both commit orders and verifies that every pending batch retains an
administrator. Expect a final `PASS` line.

### Concurrent NAAN changes on MySQL

Run [the NAAN concurrency test](../tests/Integration/naan-concurrency.php)
separately from PHPUnit. Use a disposable MySQL 8 instance on loopback with
InnoDB and Performance Schema enabled. Create an empty `dashboard_naans_test`
database for each run. Give the lab user migration and data access to that
database and SELECT on `performance_schema.data_lock_waits` and
`performance_schema.data_locks`. Use PHP with PDO MySQL and `proc_open`.

In an uncached test checkout, provide the lab's `DB_PORT`, `DB_USERNAME`
and `DB_PASSWORD`. Leave `DATABASE_URL` and `DB_SOCKET` unset.

```bash
export APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=dashboard_naans_test
export CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
php tests/Integration/naan-concurrency.php
```

The test refuses a nonempty database and runs the application migrations.
Two PHP processes submit Laravel requests as separate administrators. A test
listener holds the first request at its row lock until MySQL reports the
second waiting for that primary key. Admin API is simulated with an existing
permission. Each case checks both HTTP results, the registry fields and
the authority link. Expect six InnoDB waits and a final `PASS` line.
Discard the disposable database after the run.

### Concurrent funding requests on MySQL

Run [the funding test](../tests/Integration/funding-concurrency.php) with a
fresh local MySQL 8 instance, PHP CLI, PDO MySQL and `proc_open`. Use the
uncached testing configuration and set `DB_PORT`, `DB_USERNAME` and
`DB_PASSWORD` for the empty `dashboard_funding_test` database on loopback.
Leave `DATABASE_URL` and `DB_SOCKET` unset.

```bash
export APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=dashboard_funding_test
export CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
php tests/Integration/funding-concurrency.php
```

The test migrates the empty database. A separate PHP process submits the
first request to a simulated Admin API. The coordinator observes the call
in a lab table and submits the same UUID while the first response is blocked.
It then releases or terminates the child and repeats the request. Expect two
PASS lines with one upstream call each. Discard the lab database afterwards.

### PID transfer interruption on MySQL

Run [the standalone recovery test](../tests/Integration/pid-recovery.php) in
an uncached testing checkout with PHP CLI, PDO MySQL and `proc_open`. Use a
fresh disposable MySQL 8 instance on loopback with an empty database named
`dashboard_pids_test`. Supply the local `DB_PORT`, `DB_USERNAME` and
`DB_PASSWORD`. Leave `DATABASE_URL` and `DB_SOCKET` unset.

```bash
export APP_ENV=testing APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=dashboard_pids_test
export CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
php tests/Integration/pid-recovery.php
```

The test runs migrations, simulates Admin in two local test tables and kills
its own child PHP process after a simulated owner change. It advances the
application test clock past the interrupted claim and checks the exact
sequence of calls and receipts. Expect a final PASS line with four calls,
three changes and three receipts. Discard the lab database afterwards.

## Deliver a change

Commit in this repository, update the Dashboard source pin in the lab inventory,
and review a deployer update for service `dashboard`. Use `--data-compatible`
only for changes compatible with existing SQL/files without migrations. A normal
update does not rerun completed migrations. If the change needs schema setup,
validate it on a new disposable lab through the installation workflow before
planning an explicit migration for existing data. Never modify the generated
managed environment or staged source tree to deliver the change.
