# dARK Dashboard Web

New platform developer: follow [developer onboarding](https://github.com/LA-Referencia-IOI/dark-deployer/blob/main/docs/developer-onboarding.md)
for the complete local stack, signed requests and component iteration.

The dARK Dashboard uses Laravel 8 and AdminLTE to manage authorities, NAANs
and wallets. Home shows the on-chain ARK count. Published ARKs lists recent
creation events. Workers reports on metadata, replication and chain processing.
dARK Liveness checks service responses and latency.

Open `/documentation` under the Dashboard base URL (for example,
`/admin/documentation` behind a gateway) for the public guide to identifiers,
metadata queries, publication and monitoring. No sign-in is required for the guide.
The operational views require a Dashboard account.

See [architecture and operational boundaries](docs/architecture.md) for local
state, upstream calls, authentication and the scope of service checks.

For PHP, assets, isolated databases and tests, see
[Dashboard development](docs/development.md). The managed runtime uses a staged
committed source snapshot; edits to the original checkout need an explicit update.

## Stack

- PHP 8, deployed with the `ambientum/php:8.0-nginx` image (nginx + PHP-FPM)
- laravel/framework (8.x) with `jeroennoten/laravel-adminlte`, `laravel/ui`,
  `laravelcollective/html`, `nesbot/carbon`, `bensampo/laravel-enum`,
  `fruitcake/laravel-cors`, `guzzlehttp/guzzle`, `laravel/sanctum`,
  `laravel/tinker`
- MySQL 8.0 (`dashboard-mysql` service, database `dark`)
- Versioned static assets served from `public/`. Node.js is only needed for JavaScript tests.

---

## Deployment

Use [dark-deployer](https://github.com/LA-Referencia-IOI/dark-deployer)
for every installation and update, including sandbox deployments. Select the
Dashboard and its public gateway route in the [v3 inventory](https://github.com/LA-Referencia-IOI/dark-deployer/blob/main/examples/operator-inventory/README.md).
The deployer resolves the component revision, renders configuration and
coordinates the services on each machine.

For a new deployment, open **Inventories** in `./deploy.sh tui` or run
these commands from the dark-deployer checkout. Replace the placeholders
with the inventory path and the IDs returned by the plan.

```bash
./deploy.sh preflight-operator --inventory INVENTORY
./deploy.sh operation plan --kind install --inventory INVENTORY
./deploy.sh operation show --deployment DEPLOYMENT_ID --operation OPERATION_ID
```

Review the scope and resolve any blockers before approving the operation.
Use **Apply** in the TUI or run the approved operation from the CLI.

```bash
./deploy.sh operation apply --deployment DEPLOYMENT_ID --operation OPERATION_ID
```

For an interrupted operation, inspect the recorded result and use **Resume**
on the same operation. For an existing installation, prepare an **Update**
and review migration requirements separately. See the [operator guide](https://github.com/LA-Referencia-IOI/dark-deployer/blob/main/docs/deployer.md).
The component installer `install.py` has been removed. Replace external
calls to it with this workflow. Preserve the existing application key and
database when updating.

### Managed services

| Service             | Role                                                                                                        |
| ------------------- | ----------------------------------------------------------------------------------------------------------- |
| `dashboard`         | Laravel application served by the pinned `ambientum/php:8.0-nginx` image; the component checkout is bind-mounted at `/var/www/app` |
| `dashboard-mysql`   | MySQL 8.0 database                                                                                          |
| `dashboard-migrate` | One-shot setup container: `php composer.phar install --no-dev`, `php artisan optimize:clear`, then `php artisan migrate --force` |

Each service receives an env file rendered from the resolved inventory plus the
shared `dashboard-runtime-env` secret (private runtime values such as the
database password, shared by the dashboard and its database).

### Public URL prefix and proxy headers

The dashboard is never published directly. The edge proxy exposes it under the
route declared in the operator inventory (for the local-ha example, `/admin/`
on the loopback gateway, i.e. `http://localhost/admin/`). The gateway forwards
the standard proxy headers and sets `X-Forwarded-Prefix` to the public mount
path. The application's `TrustProxies` middleware (`app/Http/Middleware/TrustProxies.php`)
trusts all proxies and all `X-Forwarded-*` headers — including
`HEADER_X_FORWARDED_PREFIX` — but Laravel 8 can drop the prefix when saving a guest destination.
The exception handler builds the return URL from the configured public root. The renderer pins `APP_URL` and
`ASSET_URL` to the public gateway URL and keeps the upstream cookie path at `/`
(nginx rewrites the cookie path to the public path with `proxy_cookie_path`).
The container is intentionally HTTP-only; TLS terminates at the edge proxy.

### Runtime configuration

Environment injected into `dashboard.env` by the renderer (every value is
derived from the inventory graph; local-ha example values shown):

| Variable                                            | Rendered value                        | Purpose                                              |
| --------------------------------------------------- | ------------------------------------- | ---------------------------------------------------- |
| `APP_URL`, `ASSET_URL`                              | `http://localhost/admin`              | Absolute base URL for generated links and assets      |
| `SESSION_PATH`                                      | `/`                                   | Upstream cookie path (rewritten by the gateway)       |
| `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`             | `dashboard-mysql`, `dark`, `dark`     | Database connection (password from the runtime secret) |
| `ADMIN_API_BASE_URL`                                | `http://admin-api:8000`               | Admin API                                            |
| `MINTER_BASE_URL`                                   | `http://minter-api:8001`              | Minter API                                           |
| `RESOLVER_BASE_URL`                                 | `http://resolver-api:8002`            | Resolver API                                         |
| `STORE_API_BASE_URL`                                | `http://store-api:8003`               | Metadata store API                                   |
| `WORKER_STATUS_URL`                                 | `http://minter-api:8001/api/v1/worker/status` | Worker status feed                            |
| `BLOCK_NUMBER`                                      | `http://rpc01:8545`                   | Primary RPC node URL (site-local RPC endpoint)        |
| `LIVENESS`                                          | `http://rpc01:8545/liveness`          | RPC liveness endpoint                                |
| `IPFS_API_BASE_URL`                                 | `http://ipfs-storage-a:5001`          | IPFS Kubo API                                        |
| `IPFS_CLUSTER_API_URL`                              | `http://cluster-storage-a:9094`       | IPFS Cluster API                                     |
| `BLOCK_EXPLORER_URL`                                | `http://localhost/explorer/`          | Public explorer route (empty when the plan has no explorer) |
| `GRAFANA_URL`                                       | `http://localhost:3000/dashboards`    | Grafana UI; set only for local monitoring stacks, left empty on remote hosts until an authenticated public monitoring endpoint is configured |
| `PROMETHEUS_URL`                                    | `http://localhost:9090/targets`       | Prometheus UI; same policy as `GRAFANA_URL`           |

### Published ARKs

Open **Operations → Published ARKs** or **See ARKs** on Home to inspect
up to five recent publication events. The owner, target and L1 CID come from the creation event. Select
**Original L2** to view the deposited metadata referenced by the current
on-chain record. It can differ from the document at creation.

All authenticated profiles have read access. The count and recent list come
from Admin API. Resolver supplies the original document on demand. The recent scan looks back up to
100,000 blocks by default. An empty result can coexist with a nonzero count.
An interrupted scan returns an unavailable result. Retry the read. Admin API
caches successful reads for 30 seconds.

### Worker monitoring

Open **Operations → Workers** for process status and queue counts. Viewer
receives aggregate observations. Operator and Administrator can also inspect
internal diagnostics in the status JSON and open the detailed failure list.

Home uses a lightweight heartbeat check. The count includes enabled workers
with a heartbeat, even while sleeping or paused. **Worker status** reflects
Minter's overall assessment. A paused worker can still have a heartbeat.

**Permanent failures** shows the total from the current Workers snapshot
when Home loads. The snapshot expires after 30 seconds. **Not checked**
means no current total is available. Select **Check workers** to see the
full status. Opening Home never triggers a full status request or extends
the snapshot lifetime. Only Operator and Administrator can open **View failures**.

A full snapshot must include metadata, replication and chain, even when a
worker is disabled. A missing process or inconsistent counters can cause a
502 response. A failed refresh clears the prior snapshot. Home then shows
**Not checked** until the next successful full request.

The replication card separates ARKs awaiting publication from published
ARKs awaiting durability confirmation. **Due** includes eligible retries.
**Scheduled** means the next check is in the future. A pending confirmation
does not establish that a peer lacks the content.

Read the two thresholds as required copies of each CID (L1 and L2). With
`pin_everywhere`, Cluster manages pinning on all peers and Minter continues
checking durability during minting. With finite replication, Minter may
request additional allocations when critical work clears. An accepted
request still needs confirmation. **Policy not reported** means Minter did
not return a boolean policy. The Dashboard never infers it from the thresholds.

The last cycle counts observed CIDs separately from the ARK queues. A
first-copy check may report only a lower bound. Temporary deferrals can be
retried. Permanent failures appear in their own count.

### Liveness and status hub

For service checks, open
**Operations → dARK Liveness** at `dashboard/tests/api-health`. This page

- runs live checks against the platform endpoints configured through
  `BLOCK_NUMBER`, `LIVENESS`, `ADMIN_API_BASE_URL`, `MINTER_BASE_URL`,
  `RESOLVER_BASE_URL`, `STORE_API_BASE_URL`, `IPFS_API_BASE_URL` and
  `IPFS_CLUSTER_API_URL`, showing status, HTTP code and latency per endpoint,
  with service URLs visible to Administrator and Operator,
- shows observability links — **Grafana** and **Prometheus** (administrators
  and operators) and **Block Explorer** (all profiles) — taken from `GRAFANA_URL`,
  `PROMETHEUS_URL` and `BLOCK_EXPLORER_URL`. Missing URLs appear as disabled
  "Not configured" buttons.

Home and Liveness validate the same JSON-RPC response for **Latest block**.
A height of zero is valid. Both pages reject redirects, mismatched request
IDs and responses containing an error. Home waits up to five seconds for
the height. Liveness checks configured endpoints in order, one at a time,
with a 15-second timeout per request.

Read the **Status** and **Diagnostic** columns together. A service can answer
HTTP 200 while reporting a failed dependency. **Degraded** means Minter or
Resolver reported limited availability. **Error** covers HTTP failures,
invalid responses and failed checks such as a JSON-RPC error or an unavailable
Minter database. **Unreachable** means the connection failed or timed out.
**Not configured** means no probe was sent. **Unavailable** means the browser
could not obtain a result from the Dashboard.

Administrators and Operators see dependency diagnostics. Viewers see a
summary. A cached Store result is labeled. Refresh repeats the same checks
without forcing a Store cache refresh. One reported block height cannot prove
block production. Peer identities cannot prove that a particular CID is
replicated. See [the eight checks](docs/dashboard-review.md#liveness-diagnostics).

Liveness is read-only for every profile. Change the managed service URLs
through the inventory and dark-deployer. The Dashboard does not edit `.env`.

For infrastructure metrics, administrators and operators can open **Grafana**
or **Prometheus** from **dARK Liveness** when those links are configured.
The Server Resources page and daily disk capture have been retired. Existing
disk samples remain in MySQL. See [the upgrade notes](docs/dashboard-review.md#server-resources-retirement).

The Dashboard does not run end-to-end tests that change platform data.
Use an external client in an isolated lab for workflows that create authorities,
authorize NAANs or mint ARKs. Liveness alone cannot verify those workflows.

### Master Wallet

Administrators can open **Master Wallet** at `/dashboard/master-wallet` to
view the current balance from Admin API and transfers to authorities recorded
by this Dashboard. Transfers appear newest first, 25 per page. If the balance
is unavailable, the list remains visible. Confirm a transaction using its hash
in Block Explorer before considering another transfer.

The **Latest block** card links to Block Explorer when configured. Use the
deployer to inspect the network topology and manage nodes.

### Service logs and backups

Use the deployer's **Logs** view (F6) to select a deployment and service.
Follow the [backup guide](https://github.com/LA-Referencia-IOI/dark-deployer/blob/main/docs/backup-configured-workflow.md)
to choose and verify structural or application-data backups. Administrators
and operators can review Minter worker errors under **Workers**.

### Authentication and exposure

The Dashboard uses English. Self-registration is disabled. Administrators
create accounts under **Users → New User**. New users default to Viewer.
Review the [global profiles and rollout checks](docs/dashboard-review.md)
before assigning Operator or Administrator.

**My profile** lets users change their name, email and password. The sidebar
shows the signed-in user's name and role. The Dashboard leaves existing
picture files and database records untouched. See [personal settings](docs/dashboard-review.md#personal-settings)
for the scope of direct file access.

Laravel enforces permissions on each Dashboard route. Operators can manage
local NAANs and inspect worker failures. Only
administrators can create authorities, authorize NAANs on chain, manage users,
change keys, or transfer funds or PIDs. The roles
apply across the deployment.

The Admin API's optional mTLS gate defaults to disabled. The Dashboard's
`AdminAuthorityApi` makes ordinary HTTP requests to its configured base URL and
does not configure a client certificate. Enabling the Admin gate requires a
compatible trusted TLS/proxy arrangement; the deployed Dashboard connection
alone does not establish mTLS. The Dashboard trusts forwarded proxy headers,
so only trusted proxies should be able to reach its application listener.

### First login

For a new database, dark-deployer creates a single Administrator. Configure
the name and email with `applications.dashboards.<id>.initial_admin`. The
default login is `admin@dashboard.invalid`. On the controller that created
the account, open **Deployments → Summary → Dashboard credentials**. Select
the web service if prompted. Copy the temporary password and change it on
first login. Remove the local credential file after verifying the new login.
See [initial Dashboard access](https://github.com/LA-Referencia-IOI/dark-deployer/blob/main/docs/deployer/inventory.md#initial-dashboard-access).

Migrations and seeds never create users. The [access review](docs/dashboard-review.md)
describes the database receipt, recovery behavior and checks for existing installations.

### Password recovery

With outbound mail configured and a reachable account email, open
`/password/reset` under the Dashboard's public URL, for example
`/admin/password/reset`. Follow the emailed link and confirm the account
email on the form. A successful reset consumes the token. The default
initial administrator address cannot receive mail. Use the first-login
procedure above for a newly provisioned administrator.

## Authority public keys for Minter access

Authority creation accepts an optional Ed25519 public key (OpenSSH
`ssh-ed25519 …` or raw 32-byte base64). It is normalized and submitted to Admin
with registration. If registration cannot be confirmed, the authority remains
pending locally and its key is retained for a manual retry. Registration uses
POST with CSRF protection.

The **Minter access** card reads the current key and fingerprint from Admin.
An unavailable lookup and an explicitly missing key have separate states.
Contact edits cannot replace keys. Pending authorities store the proposed key
locally for registration. For a registered authority, the Dashboard updates
its local copy after a valid Admin receipt or a registry read confirming the
requested key on the active authority.

Apply migration `2026_10_10_000001_add_client_public_key_to_authorities` before
using this interface. Admin must provide GET/PUT
`/api/v1/admin/authority/{uuid}/client-key` and the contract must support the
client-key registry. `services.dark.admin_api_url` configures these server-side
calls. Client private keys remain on the client and are never requested here.

### Authority navigation

The Registry menu contains **Authorities** and **NAANs**. An authority
identifies the party that signs requests. A NAAN identifies a namespace.
Administrators authorize a specific authority to use a NAAN on chain.

The authority list shows contacts, status, NAAN counts and current balances.
Select **View** for details. Each active authority uses one Admin API request
for both its permissions and its balance. Opening either page leaves local
wallet records unchanged. If a value cannot be verified it appears as
**Unavailable**. An empty list of confirmed permissions appears as **None**.

Administrators can edit contact details, manage Minter access, add funds and
select registered NAANs under **Add NAANs**. Users and Authorities keep the
public gateway prefix on every page. The Users list also keeps the name search
when moving between pages.

### Funding an authority

Apply Dashboard migration `2026_12_22_000002_create_wallet_funding_requests_table`
through the deployer before enabling this version. Finish outstanding requests
on older versions first. The migration adds an empty request table and leaves
existing transfers untouched. A browser page opened before the update needs
a refresh to obtain an order ID.

**Add funds** includes a new UUID in each rendered form. The browser sends
it with the amount and CSRF token. A replay of that form returns the saved
receipt when available. The Dashboard redirects back to the authority with
the outcome. Loading a new form creates a distinct order, even for the same
amount and recipient.

JSON callers of the authenticated Dashboard endpoint
`POST /dashboard/authority/{authority}/fund` must now include `request_id`.
Generate a UUID once per intended transfer and reuse it for that order.

The form and JSON endpoint accept **0.0001 through 9999999999.9999 dark**,
with up to four decimal places. Send a plain decimal string with one to
ten digits before the decimal point to preserve the exact input. JSON
numbers are checked after decoding. Clients that previously sent more
than four decimal places must adjust before submitting. The Dashboard
rejects invalid amounts before claiming the order or calling Admin API.

```json
{"request_id": "d75ded9e-10c6-40cf-8003-1777388f5de8", "amount": "0.05"}
```

| JSON result | What to do |
| --- | --- |
| 200 and `tx_hash` | Keep the receipt. A confirmed replay returns the same hash. |
| 422 for an invalid amount or missing or invalid UUID | Correct the input. A validation failure does not consume a new order ID. |
| 409 for a changed sender, recipient or amount | Check the original order details. |
| 409 while in progress or unconfirmed, a timeout or a lost response | Verify the transaction and pending activity on chain before deciding on a new order. |
| 500 with a confirmed hash | Keep the hash and check the local ledger. Never resend to repair the ledger. |

After an uncertain outcome, the Dashboard blocks only the original UUID.
A new UUID can move funds again. Never generate a fresh UUID automatically
after an error. Direct Admin API clients are outside this protection.

Both wallet views show **Unavailable** when a live balance cannot be
verified. A confirmed zero reads
**0.0000 dark**.

Authority detail and selection pages use a shared local style partial inspired
by Tabler's settings layout (https://preview.tabler.io/settings.html): explicit
page and section headings, explanatory subtitles, neutral panels, blue actions
and consistent spacing. Actions remain in the section body or footer.

### NAAN registry

Administrators and operators use the same form to create and edit local NAANs.
The number keeps its leading zeros. Once a NAAN is linked to an authority,
its number is read-only and Delete is unavailable. The remaining fields
stay editable. Only administrators can delete unlinked NAANs. If a new link
appears while the page is open, the Dashboard refuses deletion and explains
why. These local actions never grant or revoke blockchain permissions.
See [local NAAN registry](docs/dashboard-review.md#local-naan-registry).

#### Recovering a partial NAAN batch

**Add NAANs** processes each number independently. Read the summary before
retrying. A failure to save one link does not stop the remaining numbers.

| Result | Action |
| --- | --- |
| Authorized and linked | No further action. |
| Authorization confirmed, local link unconfirmed | Check that the local record still has the same number. After database recovery, reload **Add NAANs** and select the missing link if it remains listed. |
| Authorization unconfirmed | Check the permission in Admin before retrying. |

Each explicit retry reads the current permissions first. An existing
permission requires only the local link. If permissions cannot be read,
the Dashboard submits no authorizations.

### Authority creation retries

Each New authority form carries an encrypted token bound to the signed-in user.
The server stores its SHA-256 request key on the authority with a unique database
constraint. Repeated or concurrent submissions reuse the existing authority and
do not repeat its registration call. The key persists across restarts; historical
rows have a null key. Separate New authority forms remain separate operations.
Apply migration `2026_10_11_000001_add_creation_request_key_to_authorities`.
The submit button disables while waiting and resets on browser Back navigation.
If registration is uncertain, check the UUID in Admin before using **Complete
registration** on the existing authority. Avoid creating a second authority.
A busy Admin wallet requires waiting. A confirmed change followed by a local
database failure requires checking the registry before any further action.
Do not resend the operation to repair a local record. See
[authority confirmations](docs/dashboard-review.md#authority-confirmations).

## Authority ownership and retirement

Apply the Dashboard migration `2026_12_22_000001_create_pid_transfer_batches_table`
through the deployer before using this version. No Minter migration is required.

1. As an Administrator, open **Authorities → PID ownership & retirement →
   Manage PID ownership**. Select up to 50 published PIDs on the current page.
2. Select a destination or enter an external authority UUID. Give the
   administrative reason. **Review transfer** saves the selection in MySQL.
   Verify the destination UUID before choosing **Start transfer**.
3. The browser requests one PID at a time. Admin checks the destination's
   active status, NAAN authorization and current owner on chain. The first
   unconfirmed response stops the sequence. A request already sent can finish
   after the page closes.
4. Sign in with the same administrator account and reopen the same source.
   Refresh if a request is still in progress. After a process interruption,
   the wait lasts up to 210 seconds. Check ownership and any pending transaction
   before choosing **Resume transfer**. Confirmed rows are skipped.
   **Already at destination** needs no new transaction.
5. **Close batch and return to inventory** keeps stored receipts. Closing
   an unfinished batch requires confirmation and ends the option to resume it.
   It cannot cancel or reverse any submitted transaction.

Only one batch can be open per administrator and source. A pending batch
blocks deletion of its owner and removal of the Administrator role. The
owner must complete or explicitly close each pending batch first. Completed
batches can stay open. Receipts survive account removal. Coordinate other
administrators using the same wallet. See [recovery limits](docs/dashboard-review.md#pid-transfer-recovery).

**Deactivate authority** is available when the blockchain reports zero owned
PIDs. Stop the assigned Minter activity and settle in-flight chain submissions
first. Admin leaves local reservations and queues untouched. Retirement
preserves the Dashboard authority record.
