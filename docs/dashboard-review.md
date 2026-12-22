# Dashboard access and quality review

This review covers the Laravel Dashboard. Changes to the Dashboard login do
not affect Minter authority signatures, on-chain permissions or existing user
records. Profiles apply to the entire Dashboard deployment.

## Entry and language

- Administrators create accounts through **Users → New User**. Public
  registration and email verification have no routes, controllers or
  application templates. Password confirmation, reset and mandatory
  first-login rotation remain active. No account data was migrated.
- The reset notification uses the absolute named route once. Applying
  `url()` to Laravel's relative reset path could repeat the public prefix.
  The form includes the email from the link. Laravel checks it against
  the token before accepting a new password.
- The UI uses English, including Laravel validation, AdminLTE,
  profile forms, dialogs and feedback. There is no language selector.
  User content, record metadata, external responses and stored identifiers
  retain their original values. The configured time zone is unchanged.
- The gateway removes the public prefix before forwarding requests. Laravel
  8.83.27 can remember an internal URL when a guest opens a protected page.
  For Dashboard browser GETs, the exception handler now saves the requested
  path and query using the configured public URL. JSON requests keep the
  standard 401 response. The form suppresses a duplicate submission, while
  expired tokens still receive HTTP 419 with a link back to sign-in.
- The home page requests the latest block and counts NAANs. The block
  card links to the configured Block Explorer for all profiles.
  The browser loads the ARK count and lightweight worker status separately.
  The failure card shows a cached total or **Not checked** with a link to Workers.

## Sidebar navigation

The sidebar is defined in `config/adminlte.php`. Home links to the overview.
Registry groups Authorities and NAANs. Operations links directly
to Workers, Published ARKs and dARK Liveness for every profile. Administrators
also see Administration with Master Wallet and Users. My profile is available
to everyone. Each user can still collapse the sidebar independently.

Use named routes for public links. AdminLTE matches the internal request path
to highlight one section, including on nested pages such as worker errors.
This works both at the site root and behind a gateway that strips `/admin`.
Menu visibility follows the gates enforced independently on the routes.

Users and Authorities build pagination links from their public routes.
Both lists sort by name and then ID to keep equal names in a stable order.
Users preserves only the name filter across pages, including a search for
`0`. The paginator supplies the total without a second count query.

## Global profiles

| Capability | Administrator (0) | Operator (3) | Viewer (2) |
| --- | --- | --- | --- |
| Home, workers, aggregate failures, service health and Block Explorer | Yes | Yes | Yes |
| View authorities, balances, NAANs, recent ARKs and metadata | Yes | Yes | Yes |
| Edit own name, email, password and menu preferences | Yes | Yes | Yes |
| Detailed worker failures, Grafana and Prometheus links, service URLs | Yes | Yes | No |
| Create and edit local NAANs | Yes | Yes | No |
| Create, edit, register or deactivate authorities, change client keys and authorize NAANs on chain | Yes | No | No |
| Manage users and roles, delete unlinked local NAANs | Yes | No | No |
| Manage PID ownership and resume own batches | Yes | No | No |
| Authority funding and Master Wallet | Yes | No | No |

Every Dashboard route requires a session and one explicit gate. The same
gates control menus and actions. Roles apply to the whole deployment.
Creating a local NAAN never authorizes it on chain. All profiles use
the same read-only probes. Exercises that create or modify records belong
in an isolated lab outside the Dashboard.
All profiles read the current balance without saving samples.

The administrator form uses POST to create a user and PUT to edit one.
Creation requires a confirmed password and defaults to Viewer. Leaving the
password blank during an edit preserves the existing password. Both forms
warn before leaving with unsaved edits. My profile shares the personal fields
and omits the role selector. Personal settings reject profile changes.
Administrators assign roles through user management. Demotion and deletion
lock the administrator rows inside a transaction to protect the last administrator.
A second guard blocks removal of an administrator with any open, incomplete
PID batch. Preparation locks the same account and rechecks the role before
creating a batch. This covers a request authorized before a concurrent
account change committed. Completed and explicitly closed batches release
this restriction. Profile edits that retain Administrator remain available.
No background job transfers ownership or closes existing batches.

### Personal settings

The sidebar identifies the signed-in user by name and role. **My profile**
also displays the email address and last sign-in time. Users can change
their name, email and password. The Dashboard neither displays nor manages
profile pictures. Requests to upload or delete a picture return HTTP 404.

No database migration or storage cleanup is required. Existing files and
their records in `files` and `file_user` remain in place. A direct URL can
still serve a previously published file if the web server exposes it.

## Initial administrator

The deployer sends a dataset UUID to `dashboard:bootstrap-admin` through
stdin. Only an empty, uninitialized database requests credentials. The
deployer saves a private file locally before it sends the name, email and
random temporary password through stdin. The command hashes the password
and inserts one Administrator with `must_change_password` set. A singleton
row in `dashboard_bootstrap` records the dataset UUID in the same transaction.
The receipt survives renaming and deleting the user. An unmatched dataset
or an existing user without a receipt blocks initialization.

A temporary login allows the password form and logout. Dashboard requests
redirect to the form and JSON requests return 403. The user must confirm the
temporary password and choose a different, confirmed password. A concurrent
session authenticated with the old password must log in again.

The isolated test suite covers repeated migrations, response loss, edited
accounts, deletion, conflicts, a second session and gateway prefixes.
Run `php vendor/bin/phpunit --filter InitialAdministratorTest` in the
[testing environment](development.md#tests).

## Rollout and existing accounts

The migration `2026_12_21_000001_initialize_dashboard_access` adds a flag
defaulting to false and an empty receipt table. Existing installations keep
their accounts and passwords. A normal code update retains the migration
job receipt. Plan schema upgrades separately through the deployer. Never
run initialization to repair a missing administrator in an existing database.
Review any pre-existing demonstration accounts before allowing access.

1. Confirm a working administrator account before updating. Review existing
   accounts, including any created while registration was open. Dashboard
   access is global, including contact details and operational summaries.
2. The profile column and existing role assignments stay unchanged. ID 0 retains Administrator and ID 2 becomes Viewer. Historical
   Institution accounts (1) receive Viewer access. Unknown IDs are denied.
3. Assign Operator (3) explicitly where needed. The account form offers only
   the three current roles and defaults to Viewer. Saving a legacy account
   with Viewer selected normalizes its stored profile to 2.
4. Verify the menu and direct links for each role in a sandbox. Check the
   independent access controls of Admin API and monitoring services separately.
   Older Dashboard releases lack these route checks. Restrict access before
   rolling back.

## Authority confirmations

Registration, deactivation and public key replacement send one write to Admin
per submission. The Dashboard does not follow redirects or replay writes.
A lost reply, server error or unusable success response can trigger one
read of the requested UUID. A matching read confirms the current state.
It cannot identify which request produced that state.

| Operation | Direct evidence | Evidence after an uncertain reply |
| --- | --- | --- |
| Register | HTTP 200, requested UUID, a 20-byte hexadecimal wallet address with `0x` prefix and a boolean `active` | Read the same fields from the authority registry. Preserve the reported active or inactive state. Only save a valid balance. |
| Deactivate | HTTP 200, `status=success` and a 32-byte hexadecimal transaction hash | Confirm the same authority is inactive. This includes an already inactive authority for which Admin returns a null hash. |
| Replace client key | Same receipt requirements as deactivation | Confirm the active UUID and exact normalized Ed25519 public key. If Admin supplies a fingerprint, it must match the key. |

The hash may have a `0x` prefix. A direct receipt relies on Admin API.
The Dashboard does not query Besu separately. A proposed key for a pending
authority remains local until registration. Registration alone does not
confirm which key is currently active.

Admin reports several different conflicts with HTTP 409.

- `AUTHORITY_ALREADY_EXISTS` on registration prompts a registry read.
- `ADMIN_WALLET_BUSY` prompts the operator to wait.
- `AUTHORITY_HAS_ASSOCIATED_PIDS` on deactivation prompts the operator to
  transfer the remaining PIDs.

Other 4xx responses leave the local state unchanged. To offer deactivation,
the detail page requires an ownership summary from the blockchain for this
authority, with a zero PID count and a matching eligibility flag. Admin
independently checks ownership when processing the request.

An unconfirmed change leaves the previous local values intact. A newly
created local authority remains pending. If the registry confirms the change
but the local write fails, check the registry and the local database before
repairing the local record. Do not send the blockchain operation again.
These checks require no database migration or changes to roles.

## PID transfer recovery

Previously a single HTTP request could submit 50 transfers. A timeout could
lose the result list, and a retry could include confirmed items or a changed
destination. The Dashboard now requires the `pid_transfer_batches` migration.
MySQL stores the administrator, source, destination, reason, ordered PIDs,
confirmed outcomes and current warning. Closing releases the open slot and
retains these records. Keep administrative reasons free of credentials.

A GET only displays the saved batch. It skips the chain inventory scan because
transferred PIDs may already have left the source page. Each step consumes a
single-use token in a conditional UPDATE before calling Admin. SQL transactions
never span the HTTP call. A second conditional UPDATE saves the outcome and
rejects stale replies. The number of confirmed outcomes selects the next PID.
An interrupted claim becomes available after 210 seconds, allowing for the
180-second upstream timeout. Recovery always requires operator action.

- **Transferred** requires HTTP 200, complete status, the requested PID,
  both authority IDs, a false already-at-destination flag and a 32-byte
  transaction hash in hexadecimal.
- **Already at destination** requires the same PID, complete status, HTTP 200,
  a true flag and a null transaction hash. Admin can omit the authority IDs
  in this response. Any returned ID must match.
- **Unconfirmed** stops the batch. Resolve the cause and check the chain
  before resuming. Admin checks current ownership on an identical retry.
  A pending transaction may still settle. This check cannot prove which
  request changed ownership or guarantee exactly-once transaction submission.

The claim protects one administrator's batch. Coordinate use of the shared
Admin wallet across accounts and installations. No background process runs
the batch. Dashboard does not query Minter queues or modify reservations.

## NAAN authorization and worker monitoring

The single and batch authorization actions check the current authority in
Admin API before submitting changes. A confirmed permission can be linked
locally without another POST.
After a lost reply or server error, the Dashboard reads the registry once.
It never automatically resends the authorization.

Each confirmed permission has its own local transaction. A database failure
or concurrent renumbering can leave the link unconfirmed. The batch continues
and distinguishes successful links, confirmed permissions without a confirmed
link and unconfirmed permissions. No SQL or exception details appear in the
summary. The single-number JSON action returns HTTP 503 for a local database
failure and 409 for a changed or missing row. A failed commit can have an
unknown outcome. Check the registry and reload **Add NAANs** before retrying.
The form also lists historical local links that lack on-chain permission.
Opening the form leaves existing records intact.

### Local NAAN registry

Create and edit use the same Blade form and `NaanRequest`. Both persist only
validated fields. The number remains a string, including leading zeros.
Editing excludes only the route-bound row from the uniqueness check.
An omitted status on creation uses the database default of `active`.

Administrators and operators can edit organization, contact, template, status
and registration details. A local link to any authority, including an inactive
one, prevents renumbering and deletion. The list checks for links in the
registry query and hides Delete on linked rows. Only an administrator can
delete an unlinked NAAN.

The editor, deletion handler and local authorization step lock the same NAAN
row before checking or changing its links. If a link appeared after the list
was opened, deletion returns a validation error and preserves the row and
all links. The browser returns to the list with a message. JSON clients get
HTTP 422. Registry edits and deletions make no Admin requests. This guard
covers local associations only. It cannot identify an on-chain permission
that has no local link, and deleting a free row never revokes a permission.
No migration or historical repair is required.

### Worker monitoring

Worker views distinguish an unavailable observation from zero permanent
failures. The errors page displays filtered and overall totals separately.
Only a valid full status is cached for 30 seconds. Refresh uses a 35-second
lease for a 30-second HTTP timeout. A concurrent caller waits up to five
seconds for an in-flight refresh before reporting temporary unavailability.
The file cache coordinates processes sharing its directory. The lightweight
heartbeat, partial status and failure lists remain uncached. Home reads
only the aggregate from the current Minter snapshot. A cache miss, expired
entry or failed refresh leaves the total unknown. Reading it never renews
the entry or exposes the stored diagnostics.

Before caching, `WorkerStatusValidator` requires metadata, replication and
chain in full status, including disabled workers. Partial status calls may
report a subset. Process state must agree with the heartbeat and enabled
flags. Full health follows Minter's enabled processes and stall signals.
A disabled worker does not count as down. A partial response may omit
the reason for degraded health.

Workload requires nonnegative integer ready, waiting and failed counts.
When present, stage counts and wait reasons must reconcile with their
own grouped totals. Each error breakdown must sum to the global error
count. Minter queries errors separately from workload, so these two
observations can legitimately differ during minting. Reported replication
thresholds must satisfy 1 <= publication <= durability. The policy flag
remains optional. Unavailable probes may omit numeric observations.

Invalid status returns HTTP 502 without upstream diagnostics. A failed
explicit refresh leaves Home without a cached total until a successful
full request. Local tests cover missing workers, conflicting process
states, malformed counters, disabled processes, inconsistent breakdowns,
recovery after rejection and concurrent refreshes. PHP passed 226 tests
with 3,287 assertions, Node passed 21 tests and two concurrent refreshes
shared one simulated request.

The status endpoint applies `operate-dashboard` after the lookup, including
refreshes and cache hits. Operator and Administrator keep the full Minter
JSON. Viewer receives only selected process, workload, infrastructure and
replication fields. The projection omits exception text, URLs, arbitrary
nested fields, per-ARK records and unknown diagnostic fields. Both the
detailed error page and its JSON endpoint require the operator gate. The
private server cache holds the complete validated status, so restrict access
to its directory. Browser responses use `private, no-store`.

The replication card uses `configuration.replication.pin_everywhere` from
Minter. Missing policy is explicitly unknown. The two thresholds are
independent of allocation policy. A critical backlog can delay finite
promotion requests while mixed pages still check published ARKs. The UI
does not interpret `maintenance_blocked_by` as a halt in durability checks.
It uses `arks_awaiting_durability` for the total, falling back to the older
`maintenance_ready` field. An omitted stage in a reported breakdown is empty.
A missing breakdown renders as unavailable. The last cycle shows observed
CIDs separately from ARK counts and transient deferrals separately from
permanent failures. All diagnostic labels render as text.

## Retired Accounts module

The eleven legacy Accounts routes have been removed, including manager
selection, wallet creation, profile cards, balance lookups and direct transfers.
Old URLs return 404 for every role. Dashboard sign-in and user management
remain under Users. Authority funding and PID transfers
continue through the authority and Master Wallet screens.

The Dashboard no longer loads the legacy account relation. Historical
`accounts` rows can still contain private keys. Protect database access and
backups accordingly. No migration runs as part of this change. Retain the
existing migrations and `AccountType` enum for fresh database setup.

## Wallet operations

Only Administrators can fund authorities. The [Dashboard funding contract](../README.md#funding-an-authority)
requires a UUID for each order. The primary key of `wallet_funding_requests`
protects the entire Dashboard database across sessions and PHP processes.
It binds the first request to its administrator, destination and numeric
amount as sent to Admin. The claim commits before HTTP. Only the successful
claimant may submit, with redirects and automatic retries disabled.

The form and JSON action use the same `FundingAmount` rule. The ledger
column is `DECIMAL(18,8)`, leaving ten integer digits. Four fractional
digits match the form step. Validation runs before any order claim.
The order and ledger use the decimal representation sent to Admin.
Existing orders and ledger entries are unchanged. Reconcile any older
order outside the new limits using its original receipt and chain state.
Do not start a replacement order to work around a validation error.

Admin must return HTTP 200, `status=success` and a 32-byte hexadecimal hash
with or without the `0x` prefix. A single local transaction writes the
confirmed transfer and its receipt reference. A repeated order reads that
receipt. Without a reference the order stays blocked, even after a crash
before dispatch. A ledger failure after confirmation returns the hash to
the original caller. Check the chain before any manual decision to send
again. No expiry or automatic retry can safely infer the chain outcome.

This protects one order ID. Two forms, two different UUIDs or a call from
another installation can still send two payments. Retain the request table
with the ledger. Restoring an older snapshot, dropping the table or using
older code can lose replay protection. Reconcile outstanding transfers before
a rollback. The Admin API and Minter contracts are unchanged.

Master Wallet displays the current balance only when Admin API confirms
chain connectivity. This read never writes balance samples. Transfers are
ordered by date and ID, newest first. Pagination preserves the gateway
prefix. Administrators can read the local ledger during an Admin API outage.
The authority balance must belong to the requested UUID.
If the UUID differs, the request fails or Admin reports an error, both
permissions and balance are unavailable. Within a valid response the two
fields are checked independently. Zero balance and an empty NAAN array are
valid results. An unavailable balance never falls back to a stored amount.

## Retired local ARK forms and exports

The six local form and write routes and three TXT/JSON export routes return
404 for all profiles. The institution shortcut and the misleading export
button above the blockchain results have been removed. The exports contained
local institutional forms, unrelated to the displayed publication events.
The historical MySQL table and migrations are unchanged. The role tests insert
a synthetic row, check every retired endpoint and verify the row still exists.
Managing PID ownership through Admin API remains a separate operation.

## Published ARK queries

The four authenticated GET routes under `/dashboard/arks` keep their URLs and
permissions. The dedicated ARK view omits the duplicate name column. The
count and recent list use a shared Admin API client path. Zero and an empty
list are valid results. Failed responses and malformed payloads display an
unavailable state. Admin API can cache results and the event scan is bounded.
Core-lib discards events if a required window fails even at 64 blocks.
Admin API returns 503 and skips the cache. The existing view shows
“Recent ARKs unavailable” and still accepts an empty successful scan.
The 100,000-block lookback limits coverage even when every request succeeds.

Local regression tests cover a failure before and after the first event,
immediate retry, caching a successful empty result, and the proxy and view
messages. Both authority GETs now reuse the wallet returned by the UUID
lookup. Tests assert one lookup and one balance read, including zero ETH.
For 15 active rows this implies 30 logical chain reads instead of 45.
The browser still sends 15 requests. This estimate excludes transport
retries and does not measure live latency.

Creation events contain the initial owner, target and L1 CID. The metadata
button requests `?metadata=original` for the selected PID through Resolver,
which follows the current L1 reference. The proxy preserves original bytes and
media type and enforces a sandboxed content policy and `nosniff`. The modal
shows text only. It ignores late replies for previous selections and separates
a missing document from a failed lookup. Neither proxy follows redirects or
relays upstream error bodies.

## Server Resources retirement

The former page reported system load as CPU utilization and sampled the root
filesystem visible to PHP. Those values could not describe the resources of
the deployment's individual hosts or data volumes. Removing the page also
removes its five-second polling loop and repeated history queries.

After upgrading, both `/dashboard/server-resources` and
`/dashboard/server-resources/api-data` return 404. Use the existing Grafana
and Prometheus links on **dARK Liveness** for infrastructure monitoring when
configured. They remain visible to administrators and operators only.

Laravel no longer schedules or registers `server:record-disk-space`. If an
external scheduler invokes that specific command directly, retire that entry.
Keep shared Laravel scheduler jobs for other commands. No database migration
is required. The original migration and the `server_resource_histories` table
remain in place. The Dashboard no longer reads or writes those rows.

## Liveness diagnostics

The eight probes run sequentially in display order. Each configured
endpoint receives one read-only request with a 15-second timeout. Home
uses the same block request and response validation with a five-second
timeout. Both pages display the exact decimal height with thousands
separators and reject values outside the supported integer range.

Only HTTP 200 with a valid body can
produce Online. A 503 may still explain which dependency failed. The
Dashboard reports known fields and numeric JSON-RPC error codes. It omits
SQL messages, transport exception text and arbitrary upstream details.

| Probe | Evidence and limits |
| --- | --- |
| Besu block number | JSON-RPC 2.0, matching ID, hexadecimal result and no error. Height zero is valid. |
| Besu liveness | Besu [reports UP or DOWN](https://github.com/besu-eth/besu/blob/26.6.1/ethereum/api/src/main/java/org/hyperledger/besu/ethereum/api/jsonrpc/health/HealthService.java). UP alone cannot establish synchronization. |
| Admin API | Connected blockchain with a nonnegative block height and integer chain ID. |
| Minter | Check RPC, database and metadata storage independently. A database failure takes precedence even if storage later changes the overall status to degraded. |
| Resolver | Check chain access and metadata storage. A failed storage dependency can leave redirects available. |
| Store | Check backend health, duplicate Kubo identities and the reported peer minimum when present. Label cached responses. |
| Kubo | Require a nonempty ID. This is an identity check only. |
| Cluster | Require both Cluster and nested Kubo identities without reported errors. This does not inspect the pin queue or verify content. |

The JSON status values remain online, warning, error and offline. A warning
with no HTTP code means the URL is missing. A warning with HTTP 200 means
a service reported degradation. A failed browser refresh clears previous
values and offers another refresh. Only Administrators and Operators see
service URLs and detailed failure diagnostics.

## Operational diagnostics

Service logs and backup operations belong to the deployer. The Dashboard
exposes worker diagnostics to administrators and operators. Tests verify
that requests for log and backup endpoints return 404 for every profile
without sending external requests.

## Registry scope

An authority and its authorized NAANs define the operating relationship.
The Dashboard no longer maintains a second directory of institutions or
collects coordinates. All six institution routes and the authority balance
history endpoint return 404. The existing MySQL tables, migrations and
profile assignments are unchanged. Published ARKs keeps its public path
`/dashboard/arks` and uses the route name `arks.index`.

The deployer controls network membership. Minter validates authority
signatures independently of the Dashboard session.

## Forms and confirmation dialogs

The user list and NAAN list use one shared Bootstrap
dialog per page. The opening button supplies a named-route URL and a label.
The script displays the label as text, enables confirmation only for a
specific target and clears it when the dialog closes. The form submits the
CSRF token and DELETE method override. Route binding identifies the record.
The server checks the role and last administrator rule independently of the dialog.

The public `/documentation` page renders directly from its Blade view and
uses `public/frontEnd/images/ark-type.png`. The root redirects to sign-in.
Only include browser dependencies used by the application. The user form
uses Are You Sure to warn before navigating away from unsaved changes.

### Local navigation and form checks

PHPUnit passed 122 tests with 1,868 assertions on SQLite. Checks included
the ten sidebar destinations behind a gateway, profile visibility, user
validation, institution ownership, documentation and deletion forms.
For each profile, a test verified that reading and editing personal settings
made no queries to either file table and preserved the stored bytes and links.
All ten Node tests passed, as did the two-process cache check. A local
headless Chrome check used rendered buttons for two synthetic users and
the bundled jQuery and Bootstrap scripts. After cancelling the first
selection, confirmation targeted the second user and only the two expected
form fields were present. The browser intercepted submission locally.

## Verification scope

Local tests used PHP 8.3, the locked Laravel version, disposable SQLite
databases and simulated upstream responses. A loopback HTTP run used cookies,
CSRF and a stripped gateway prefix. The role tests check all 45 route gates and
13 page responses for each current profile and legacy ID 1, including HTTP
403 responses. Direct requests cover authority registration, funding, NAAN
authorization, user management and ownership. Tests require HTTP 404 for the
former runner, execution, log and URL editing routes for every profile.
Only administrators and operators see service URLs in HTML and JSON. Simulated
upstreams verify the method, destination and POST bodies of the eight probes.

### Registry simplification

Local tests passed on PHP 8.3 and SQLite (191 tests, 2,741 assertions), with
15 Node tests and the two-process cache check. Tests use simulated Admin API
responses. They check one request per overview, invalid or partial responses,
zero balances, empty permissions, and a gateway prefix. SQL tracing on the
administrator list, detail and overview found no writes or queries against
`institutions` or `authority_balance_histories`. All profiles retain access to
Published ARKs. Seeded rows in the retired tables survive the route checks.

### Last administrator under concurrent requests

The [MySQL test](development.md#concurrent-administrator-changes-on-mysql)
ran three times with fresh local MySQL 8.0.46 instances, InnoDB,
`REPEATABLE-READ` and PHP 8.3.37. Each case started with two administrators
targeting each other. A demotion changed the other user's role to Operator.
Both requests were observed waiting in `performance_schema.data_lock_waits`
before the coordinator released the rows.

| Concurrent actions | Runs passed | HTTP results per run | Administrators left |
| --- | ---: | --- | ---: |
| Delete / delete | 3/3 | One 302 to Users and one 403 | 1 |
| Delete / demote | 3/3 | One 302 to Users and one 403 | 1 |
| Demote / delete | 3/3 | One 302 to Users and one 403 | 1 |
| Demote / demote | 3/3 | One 302 to Users and one 403 | 1 |

All 12 cases preserved the successful actor as the sole administrator and
verified the other account's deletion or new profile. The test uses Laravel
routes and middleware with the lab session guard. It bypasses browser sign-in.
The original role review passed 48 PHPUnit tests with 1,555 assertions.

### NAAN and worker follow-up

The updated suite passed 62 tests with 1,653 assertions under PHP 8.3.37.
All eight NAAN cases also passed on disposable MySQL 8.0.46 with the same
assertions and fixtures, using per-test transactions instead of in-memory
SQLite. The four administrator concurrency cases passed again. Admin API
and Minter responses were simulated throughout.

Two PHP processes shared a real file cache. A second refresh started 10.5
seconds into a 12-second simulated upstream call. Both succeeded with one
request to Minter. Three Node tests exercised the view scripts with DOM
and HTTP doubles, including a 503, a stale response and filtered pagination.

Repeat the automated checks with the isolated setup in [development.md](development.md).
Before rollout, verify login through the actual gateway, including a protected
bookmark with filters, password errors, back navigation, sign-out and a stale
form. The review does not certify the deployed PHP/MySQL environment.

### Accounts retirement and wallet checks

The Accounts removal passed 66 PHPUnit tests. With the wallet changes,
79 tests passed with 1,684 assertions under PHP 8.3.37 and SQLite. The three
Node view tests and two-process worker cache check also passed.

A separate run against disposable MySQL 8.0.46 passed 18 cases with 182
assertions covering the retired routes, historical rows, balance permissions
and wallet operations. The lab used per-test transactions and installed
a test-only rejection trigger before the tests because MySQL DDL commits
implicitly. The four administrator concurrency cases passed again.
Admin API was simulated. No live funds were sent.

### Local ARK retirement and published queries

The first change passed 83 PHPUnit tests and three Node tests. The combined
suite passed 88 PHPUnit tests with 1,703 assertions on PHP 8.3.37 and SQLite,
seven Node tests and the two-process cache check. Four retirement cases also
passed with 92 assertions on disposable MySQL 8.0 using per-test transactions.
They exercised all profiles, the nine removed routes, historical row retention
and the rendered institution and ARK pages.

Admin API and Resolver responses were simulated. Tests covered original XML
bytes with Unicode and CRLF, missing metadata, redirects, failures and invalid
payloads. Node tests exercised the Blade scripts with a simulated DOM, including
an out-of-order response after switching ARKs. No live deployment was queried.

### Server Resources regression checks

The full PHP suite passed 93 tests with 1,713 assertions on SQLite. The seven
Node view tests and the two-process cache check passed. A separate disposable
MySQL 8.0 run passed nine cases with 122 assertions using per-test transactions.
The cases covered menu and monitoring link visibility, both removed endpoints,
preservation of a historical sample for each profile and absence of the disk
capture from Artisan and the Laravel schedule.

### Authority lifecycle checks

Run `php vendor/bin/phpunit --filter 'AuthorityLifecycleTest|AuthorityClientKeyTest'`
in the [isolated testing environment](development.md#tests). The tests use
SQLite and simulated Admin requests. They cover successful writes, lost replies,
duplicate registration, conflicting UUIDs, malformed receipts, mismatched keys,
unavailable reads, ownership checks and a local SQL failure after confirmation.
The lost-reply test checks the method and URL of each call for all three writes.

The isolated PHP 8.3.32 run passed 20 authority tests with 132 assertions.
The full suite passed 141 tests with 2,043 assertions, all 10 Node tests and
the two-process cache check. This run used no live blockchain or MySQL server.

### NAAN registry checks

On PHP 8.3.32, `php vendor/bin/phpunit --filter NaanAuthorizationTest` passed
12 tests with 117 assertions. Cases included a link added between listing
and deletion, a direct JSON request, an inactive authority, a list with both
linked and unlinked rows, and shared form validation. The full suite passed
145 tests with 2,107 assertions, 10 Node tests and the two-process cache check.
These tests used disposable SQLite and simulated services. The stale-page
test exercises the order of requests without measuring MySQL lock contention.

### Concurrent NAAN changes on MySQL

The [integration test](development.md#concurrent-naan-changes-on-mysql)
passed three times on fresh MySQL 8.0.46 instances with InnoDB,
`REPEATABLE-READ` and PHP 8.3.32. Each of the 18 cases observed a lock
wait on the NAAN primary key in Performance Schema before releasing
the first request. The test checked the database after both requests ended.

| First request | Waiting request | HTTP in order | Final state | Passed |
| --- | --- | --- | --- | ---: |
| Link | Delete | 200 / 422 | Original number and link preserved | 3/3 |
| Delete | Link | 302 / 409 | Row removed, no link | 3/3 |
| Link | Renumber | 200 / 422 | Original number, details and link preserved | 3/3 |
| Renumber | Link | 302 / 409 | New number saved, no link to the old number | 3/3 |
| Link | Edit contact | 200 / 302 | Link, updated organization and email saved | 3/3 |
| Edit contact | Link | 302 / 200 | Updated organization, email and link saved | 3/3 |

HTTP 302 redirected to the NAAN list after a successful local write.
HTTP 409 means the original row disappeared or changed number before the
Dashboard could attach it. Admin API reported an existing permission through
a test double. The test covers local MySQL consistency. It makes no claim
about concurrent blockchain submissions or changes to remote permissions.

### PID transfer interruption and resumption

The [MySQL recovery test](development.md#pid-transfer-interruption-on-mysql)
passed with PHP 8.3.32 and disposable MySQL 8.0.46. PHP process A saved the
first receipt. Process B obtained the next claim and recorded the simulated
owner change for PID B. A competing claim returned 409. The test killed
process B before saving its receipt and advanced the test clock by 211 seconds.

| PID | Admin calls | Simulated owner changes | Saved outcome |
| --- | ---: | ---: | --- |
| A | 1 | 1 | Transferred |
| B | 2 | 1 | Already at destination |
| C | 1 | 1 | Transferred |

The [feature suite](../tests/Feature/PidTransferTest.php) passed seven tests
with 312 assertions, including logout, an interrupted request, a late reply,
an immutable destination, invalid receipts and a 50-PID batch reopened at
the midpoint. The full local run passed 152 PHPUnit tests with 2,443
assertions, 13 Node tests and the two-process worker cache check. Node used
a simulated DOM. Admin API and chain effects were simulated throughout.
No deployed service was contacted.

### Funding replay and pending PID ownership

Local tests used PHP 8.3.32, PHPUnit 9.6.20 and disposable MySQL 8.0.46
instances. Admin API was simulated. No live wallet or chain was used.

| Concurrent actions | Observed result |
| --- | --- |
| Same order during submission, then after confirmation | HTTP 409, then 200 with the recorded receipt. One upstream call. |
| Same order during submission, then after killing the sender | HTTP 409 both times. One upstream call and no confirmed ledger entry for that order. |
| PID preparation before deletion or demotion | The account change returned 422. The administrator and pending batch remained. |
| Deletion or demotion before PID preparation | Preparation returned 403. No orphaned batch was created. |

The [administrator test](development.md#concurrent-administrator-changes-on-mysql)
observed InnoDB lock waits in both orders for each action. All four last
administrator cases passed again. The [funding test](development.md#concurrent-funding-requests-on-mysql)
counted simulated upstream calls independently of the ledger. The existing
PID interruption test also passed. The full local run passed 159 PHPUnit
tests with 2,543 assertions, 13 Node tests and the two-process cache check.

### Liveness regression checks

The [feature tests](../tests/Feature/LivenessTest.php) passed 28 cases with
204 assertions. The [view tests](../tests/Integration/liveness.cjs) covered
partial results, failed refreshes and successful retries with a simulated DOM.
The full local suite passed 187 PHPUnit tests with 2,747 assertions, 15 Node
tests and the two-process cache check.

A loopback HTTP server supplied synthetic responses to the real PHP client.
The server received exactly six GETs and two POSTs. The block request used
`eth_blockNumber` and the other POST read Kubo identity. The same run showed
a JSON-RPC error (-32603) alongside a live Besu process, a disconnected Admin
API, failed Minter database and storage, degraded Resolver storage, Store
HTTP 503 with zero visible peers out of one required, a responding Kubo and
a Cluster unable to confirm its Kubo identity. No deployment was queried.

### Worker visibility and replication

Local checks passed on PHP 8.3 and SQLite (194 tests, 2,814 assertions), with
19 Node tests and a two-process cache check. Two concurrent refreshes made
one simulated Minter call. Tests covered both cache population orders,
explicit refresh, partial reads, failed reads, restricted error routes and
unexpected nested data. The view tests covered both policies, an absent
policy, non-default thresholds, zero counts and an unavailable last cycle.

A separate local contract check passed FastAPI test-client responses through
Laravel and the worker view using a simulated DOM. Both policies used a
publication threshold of 2 and a durability target of 4. With metadata work
pending, the card showed one due availability check and two published ARKs
awaiting durability (one due and one scheduled). The recorded cycle had four
observed CIDs at target and two below. The operator diagnostics remained
absent from the Viewer response. These are synthetic observations, not a
measurement of live replicas.

### Home and Liveness regression checks

The local PHP suite passed 211 tests with 2,998 assertions on PHP 8.3
and SQLite. All 21 Node tests passed with simulated browser elements.
Two concurrent refreshes shared a single 12-second simulated Minter call.

- Fourteen response cases exercise both pages, including genesis, an exact
  height above 2^53, mismatched IDs, errors alongside a result, partial
  responses and redirects. The eight Liveness requests matched the order
  of the displayed results.
- Home read a 29-second-old snapshot without extending it. After 31 seconds
  the page showed **Not checked**. Tests covered a different Minter URL,
  zero failures, failed refresh, cache failure and Viewer access.
- Browser script tests checked the two lightweight requests, enabled worker
  counts, a degraded status with live heartbeats and unavailable responses.

These checks used local HTTP doubles. No deployed service was contacted.

### Partial permissions, public page links and funding precision

Local regression checks passed on PHP 8.3.32 with SQLite and simulated
upstreams (218 tests, 3,122 assertions). All 21 Node tests passed.
Two concurrent refreshes made one simulated Minter request.

- The gateway tests followed Users and Authorities links in both directions
  under `/admin`. Users retained an encoded ampersand in the name filter
  and excluded unrelated query parameters.
- In SQLite, a four-number batch produced two successful links, one failed
  local insert and one Admin denial. Retrying the missing link made no
  additional Admin write. A single-number failure returned a controlled 503.
- In disposable MySQL 8.0.46, an insert trigger rejected the second of three
  links. The first and third persisted. After removing the trigger, an
  explicit retry completed all three links with three simulated Admin POSTs
  in total. All six InnoDB concurrency cases passed.
- The same MySQL lab stored `0.00010000` and `9999999999.99990000` exactly.
  Two invalid submissions and two replays produced no extra Admin writes.
  Concurrent requests returned 409. Replaying a confirmed order recovered
  its receipt. Replaying after sender interruption remained blocked.

No migration or live service was required.

### Authentication cleanup and installation review

The managed deployment uses `dashboard-migrate` for dependencies and
migrations and `dashboard:bootstrap-admin` for the first account on a new
dataset. No active deployer recipe invoked the old component installer.
Its standalone Compose file was absent, and the managed branch still
rewrote configuration, regenerated the application key and ran migrations.
The script was inspected without executing it. External jobs must use
[dark-deployer](../README.md#deployment) instead.

The unused registration image and scaffold pages were removed, including
the unrouted Home controller with a debug stop. The active Dashboard Home
controller remains in its Dashboard namespace. The old static registration
image URL is no longer supplied by the component.

Local checks on PHP 8.3.32 and SQLite passed 222 tests with 3,210 assertions,
21 Node tests and a two-process cache check. Blade compilation succeeded.
All 60 routes matched the previous revision, including HTTP methods,
controllers and middleware, with and without the previous configuration cache.

The reset test generated the mail action URL using a simulated notification
at the site root and behind a gateway stripping `/admin`. It read the
rendered form, rejected a different email, reset the password, rejected
token reuse and authenticated with the new password. No mail was delivered
and no deployment was contacted.

### Service and controller simplification

AdminAuthorityApi builds a fresh JSON request per operation and encodes the
authority UUID as a single path segment. Deadlines remain operation-specific.
The shared setup never follows redirects or retries a write. Funding and NAAN
authorization still propagate connection failures to their callers.

WorkerStatusCache owns the full snapshot, lock and expiry. WorkerStatusValidator
checks both monitoring responses and filtered error pages. WorkerController
still filters the result by role after the cache lookup. Settings uses the
authenticated user's sidebar preference and returns the same JSON on success.

Local checks passed on PHP 8.3 with SQLite (227 tests, 3,299 assertions) and
Node (21 tests). The HTTP fake checked encoded paths, JSON requests, disabled
redirects and deadlines of 5, 30, 60, 120 and 180 seconds. Two PHP processes
shared a single simulated 12-second Minter request. No live services were used.

### Static asset review

The managed snapshot serves checked-in files directly. The active AdminLTE
layout never loaded the Mix outputs. The documentation page requested a
missing stylesheet and now uses its embedded styles alone. The empty icon
and unused favicon links were removed. The public tree retains the minified
libraries used by the layout, referenced source maps, webfonts and the Popper
license for Bootstrap's bundle. Standalone Popper, iCheck, duplicate library
builds and unused Font Awesome stylesheets were removed. The two unused
Portuguese PDFs under `public/files` are absent from this release. Direct
links to those files will stop working when this revision is deployed.

The repository no longer ships Prettier, its PHP plugin, npm or Yarn manifests
or lockfiles. Node runs the integration tests with its built-in test runner.

An isolated checkout with existing Composer dependencies and no node_modules
passed Blade compilation, 228 PHP tests (3,430 assertions), 21 Node tests and
the two-process cache check. The gateway test checks references on login,
password reset, documentation and authenticated settings. All 15 local font
files referenced by the retained CSS were present. External fonts were not
fetched. No PHP dependency or deployment recipe changed.

### Public documentation

The public guide is a single English Blade view. It retains the ARK diagram
and explains Resolver queries, creation events, current metadata and worker
observations. The old placeholder sections and duplicate DSpace anchor were
removed. The route and authentication rules are unchanged. Links to the
removed template fragments no longer select a section.

The gateway test loads the guide without authentication, checks the prefixed
sign-in link and verifies a single destination for every navigation fragment.
Blade compilation, 228 PHP tests (3,446 assertions), 21 Node tests and the
two-process cache check passed locally. No live Resolver or Minter was queried.
