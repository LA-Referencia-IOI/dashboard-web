# Dashboard access and quality review

This review covers the Laravel Dashboard. Changes to the Dashboard login do
not affect Minter authority signatures, on-chain permissions or existing user
records. Profiles apply to the entire Dashboard deployment.

## Entry and language

- Public self-registration is disabled. Neither GET nor POST at `/register`
  is routed. The password reset routes remain registered. Existing users
  sign in as before. Administrators create accounts through **Users → New User**.
- The UI uses English, including Laravel validation, AdminLTE, date pickers,
  profile forms, dialogs and feedback. There is no language selector.
  User content, record metadata, external responses and stored identifiers
  retain their original values. The configured time zone is unchanged.
- The gateway removes the public prefix before forwarding requests. Laravel
  8.83.27 can remember an internal URL when a guest opens a protected page.
  For Dashboard browser GETs, the exception handler now saves the requested
  path and query using the configured public URL. JSON requests keep the
  standard 401 response. The form suppresses a duplicate submission, while
  expired tokens still receive HTTP 419 with a link back to sign-in.
- The home page requests the latest block and counts NAANs. It no longer
  waits for an unused legacy counter or probes each registered network.
  The ARK count and worker status are still loaded separately.

## Global profiles

| Capability | Administrator (0) | Operator (3) | Viewer (2) |
| --- | --- | --- | --- |
| Home, workers, aggregate failures, resources, service health and Block Explorer | Yes | Yes | Yes |
| View authorities, balances, institutions, NAANs, recent ARKs and metadata | Yes | Yes | Yes |
| Edit own name, email, password, picture and menu preferences | Yes | Yes | Yes |
| Detailed worker failures, Grafana and Prometheus links, service URLs | Yes | Yes | No |
| Create and edit institutions under existing authorities and maintain local NAANs | Yes | Yes | No |
| Export local ARKs | Yes | Yes | No |
| Create, edit, register or deactivate authorities, change client keys and authorize NAANs on chain | Yes | No | No |
| Manage users and roles, remove registry records and modify local ARKs | Yes | No | No |
| Wallets, transfers, network, logs, backups and health URL configuration | Yes | No | No |
| Run integration tests and download their output | Yes | No | No |

Every Dashboard route requires a session and one explicit gate. The same
gates control menus and actions. Operator access covers every institution.
Creating a local NAAN never authorizes it on chain. The integration runner
can register an authority, so it requires Administrator even when launched
directly. Routine health checks exclude the wallet creation endpoint.
Authority balance queries return live results to all profiles. Only an
administrator's query can persist wallet details or balance history.

Personal settings accept only personal fields and reject profile changes.
Only the owner can change their picture. Administrators assign roles through
user management. Demotion and deletion lock the administrator rows inside a
transaction to protect the last administrator.

## Rollout and existing accounts

1. Confirm a working administrator account before updating. Review existing
   accounts, including any created while registration was open. Dashboard
   access is global, including contact details and operational summaries.
2. Keep the existing integer column. No migration or bulk reassignment is
   needed. ID 0 retains Administrator and ID 2 becomes Viewer. Historical
   Institution accounts (1) receive Viewer access. Unknown IDs are denied.
3. Assign Operator (3) explicitly where needed. The account form offers only
   the three current roles and defaults to Viewer. Saving a legacy account
   with Viewer selected normalizes its stored profile to 2.
4. Verify the menu and direct links for each role in a sandbox. Check the
   independent access controls of Admin API and monitoring services separately.
   Older Dashboard releases lack these route checks. Restrict access before
   rolling back.

## Other findings for a separate change

| Area | Finding and follow-up |
| --- | --- |
| Accounts | Both create views failed with test data. The optional institution parameter is required by the controller, and the form calls a missing `Institution::getNaan()`. The database now requires an authority. Decide whether to retire this path or align it with the authority model. |
| Local ARKs | Editing an ARK with missing fields can fail on undefined defaults. The edit action renders the creation form. Decide whether local edits belong alongside data from Admin and Resolver. |
| Financial operations | Legacy wallet creation and transfers use GET. The legacy transfer code places private material in a URL. Review removal or replacement before use. |
| Authority state | NAANs are attached locally before remote confirmation. Distinguish pending authorization from confirmed state. Check the registry before retrying. |
| Workers | A failed errors request can look like zero failures. The full-status cache lock expires after 10 seconds while its request can take 30 seconds. Distinguish missing data from zero and test concurrent refreshes. |
| Resources | Load average is labeled as a percentage. Disk usage measures the Dashboard filesystem. Ascending order with a limit of 30 selects the oldest samples. Clarify the scope and show the latest samples. |
| Network and diagnostics | Logs and backup use fixed external destinations. The network-check API returns HTTP 404 even on its success branch. The integration runner does not implement Minter's signed requests. Review compatibility before running it. |
| Maintainability | Menu entries live in both configuration and the event provider. Form templates retain unrelated legacy branches. Consolidate only after deciding which actions to keep. |

## Verification scope

Local tests used PHP 8.3, the locked Laravel version, disposable SQLite
databases and simulated upstream responses. A loopback HTTP run used cookies,
CSRF and a stripped gateway prefix. The role tests check all 87 route gates and
18 page responses for each current profile and legacy ID 1, including HTTP
403 responses. Direct requests cover authority registration, funding, NAAN
authorization, user management, ownership and the indirect integration runner.
The three legacy rendering failures above came from a broader route check
with sample records.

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
The separate PHPUnit run passed 40 tests with 1,448 assertions.

Repeat the automated checks with the isolated setup in [development.md](development.md).
Before rollout, verify login through the actual gateway, including a protected
bookmark with filters, password errors, back navigation, sign-out and a stale
form. The review does not certify the deployed PHP/MySQL environment.
