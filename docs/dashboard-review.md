# Dashboard access and quality review

This review covers the Laravel Dashboard. Changes to the Dashboard login do
not affect Minter authority signatures, on-chain permissions or existing user
records. The access table describes the current implementation. A replacement
policy is still pending approval.

## Entry and language

- Public self-registration is disabled. Neither GET nor POST at `/register`
  is routed. The password reset routes remain registered. Existing users
  sign in as before. Account creation is available from **Users → New User**.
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

## What each profile can reach today

All 87 routes in the Dashboard group require a session. The table covers
application authorization at the route and controller level. Validation,
record state and upstream checks can still reject an action. Access to an
action does not establish that it will complete.

| Capability | Administrator (0) | Institution (1) | User (2) |
| --- | --- | --- | --- |
| Home, workers, failures, server resources and service health | Yes | Yes | Yes |
| Block Explorer link when configured | Yes | Yes | Yes |
| Grafana and Prometheus links when configured | Yes | Hidden | Hidden |
| Profile, password and profile image controls | Yes | Yes | Yes |
| List, create, update and delete Dashboard users | Yes | Yes | Yes |
| Manage authorities, institutions and NAANs | Yes | Yes | Yes |
| Register or retire authorities, change client keys, authorize NAANs, fund wallets and transfer PIDs | Yes | Yes | Yes |
| Read recent ARKs and metadata, manage and export local ARKs | Yes | Yes | Yes |
| Network, accounts, wallet actions, logs and backup views | Yes | Yes | Yes |
| Run integration tests, download results and edit health-check URLs | Yes | Yes | Yes |

The only profile-specific branch found in these controllers filters the
observability links in `TestController::apiHealth`. External monitoring
systems have their own access controls. Some routes are absent from the menu.
The API network check in `routes/api.php` is separate from the Dashboard group.

### Decisions before granting access to more operators

1. Decide who may administer users and profiles. The settings form shares the
   user editor and includes the profile field. `SettingRequest` and
   `SettingController` do not enforce owner-only edits or protect role changes.
   Image operations also need consistent ownership checks.
2. Decide whether institutions need a scoped view or write access. The current
   user schema has no institution or authority association. The profile alone
   cannot establish which records belong to a user.
3. Decide which operations belong in the Dashboard. Health checks and the
   integration test have different effects. The test can create records and
   submit transactions. Editing a local environment file conflicts with
   deployer-managed configuration.
4. Before enforcing a policy, agree on the role matrix and test each protected
   action directly, including denials with no database or upstream effects.
   Keep the menu consistent with server-side enforcement.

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
CSRF and a stripped gateway prefix. A separate smoke check opened 18 pages per
profile, including the user, authority, NAAN and network forms. The three
legacy rendering failures above came from a broader route check with sample
records. The profile review did not execute live administrative effects.

Repeat the automated checks with the isolated setup in [development.md](development.md).
Before rollout, verify login through the actual gateway, including a protected
bookmark with filters, password errors, back navigation, sign-out and a stale
form. The review does not certify the deployed PHP/MySQL environment.
