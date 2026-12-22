# Dashboard architecture and operational boundaries

The Dashboard is a Laravel application for administrators, operators and viewers.
Its MySQL records, the Admin API's blockchain records and the Minter's
publication state are separate stores. The [README](../README.md) describes the
deployer's generated configuration and startup; this page maps the application
code and service interactions.

## Requests and data

```mermaid
flowchart LR
    B[Browser] -->|session, CSRF| G[Edge proxy]
    G --> L[Laravel Dashboard]
    L --> DB[(Dashboard MySQL)]
    L -->|authority management, ARK statistics| A[Admin API]
    L -->|worker status and diagnostics| M[Minter API]
    L -->|original metadata| R[Resolver API]
    L -->|health and diagnostic requests| S[Store, RPC and IPFS APIs]
```

`routes/web.php` groups Dashboard routes under `/dashboard` and Laravel's
`auth` middleware. The registry contains authorities and NAANs.
The deployer inventory defines the nodes and their network connections.
The edge prefix is deployment-specific; for example, the gateway may publish
`/dashboard` beneath `/admin/`. `TrustProxies` trusts forwarded headers from
all proxies, so network policy must restrict direct access to the application.

| Code | Responsibility |
|---|---|
| `app/Http/Controllers/Dashboard/AuthorityController.php` and `app/Services/AdminAuthorityApi.php` | Local authority records and Admin requests for registration, keys, ownership counts and retirement |
| `app/Http/Controllers/Dashboard/FundingController.php` | Claim each funding UUID before submitting to Admin API and link confirmed requests to the local wallet ledger |
| `app/Http/Controllers/Dashboard/PidTransferController.php` and `app/Models/PidTransferBatch.php` | Read on-chain PID inventory, save the selection and process one ownership change per step through Admin API |
| `app/Http/Controllers/Dashboard/ArkController.php` | Published ARK counts and recent events from Admin API, original metadata from Resolver |
| `app/Http/Controllers/Dashboard/MasterWalletController.php` | Read current balance through Admin API and page through local authority transfers |
| `app/Http/Controllers/Dashboard/WorkerController.php` | Request status and failure pages from Minter and apply role filtering after the lookup |
| `app/Services/WorkerStatusCache.php` | Cache validated full responses for 30 seconds per Minter URL, coordinate concurrent refreshes and expose the permanent failure count to Home |
| `app/Services/WorkerStatusValidator.php` | Check heartbeat, workload, infrastructure and failure page consistency before serving responses. Partial status calls may report a subset of workers. |
| `app/Services/WorkerSummary.php` | Select the aggregate fields visible to Viewer after each status lookup, including shared cache hits |
| `app/Http/Controllers/Dashboard/LivenessController.php` | Fixed read probes, role-based visibility and links to observability tools |
| `app/Services/LivenessDiagnostic.php` | Validate service responses and share the block request, validation and height formatting with Home |
| `app/Models/`, `database/migrations/` | Local users, authorities, NAANs and related records |
| `config/services.php` | Service and observability URL configuration |

The Dashboard never reads or writes the historical `arks` table. Minter manages
reservations and publication. Admin API reads chain statistics and events,
and Resolver retrieves the original metadata for the current on-chain ARK.
Dashboard authority registration coordinates a local record with a remote Admin
transaction. A pending local authority is not proof that registration succeeded.
See [authority-first architecture](authority-first-architecture.md) for the
local entity relationships.

For an active authority, the list and details views use the same read-only
`api-data` endpoint. One `GET /api/v1/admin/authority/{uuid}` supplies the
wallet and permissions. Administrator-only checks for ownership and client
keys remain separate. The number of authorities comes from the paginator.

## Authentication and external calls

The Dashboard uses Laravel's session guard. Public self-registration is
disabled. Only administrators can manage users. Each authenticated Dashboard
route uses one of three Laravel gates defined in the Auth service provider.
Menus and forms use those same gates. Review the
[current profile matrix](dashboard-review.md) before granting access.
Only the installation command creates the initial Administrator. Migrations
and seeders never provision accounts. The first login requires a password
change before any protected page or API can be used.

Admin requests in `AdminAuthorityApi` use Laravel's HTTP client and do not
configure a client certificate. Admin's optional mTLS gate requires a separately
configured trusted TLS/proxy path when enabled. Minter DARK2 request signing is
a separate mechanism.

## Liveness and external tests

dARK Liveness is read-only for every role. Managed service URLs come from
the deployer. Administrators and operators can see them. Viewer responses
omit service URLs from HTML and JSON and hide upstream error details.
There is no editor or endpoint for writing configuration to `.env`.

The existing `/dashboard/tests/api-health` URL remains available. Loading
the page or refreshing it asks the server to check eight configured services.
The server selects the URLs and request bodies and does not follow redirects.
Six probes use GET. The two POSTs read the Besu block number
(`eth_blockNumber`) and Kubo identity (`/api/v0/id`). Results describe service
responses at the time of the check. They cannot establish publication,
replication or recovery.

The check endpoint returns one row per configured or missing probe. The
HTTP code belongs to the upstream request. A successful Dashboard response
can include individual failed checks. Each check keeps its 15-second timeout
and runs once, sequentially. The Dashboard interprets each JSON response
against its service contract and never forwards exception text or raw error
bodies. The UI distinguishes a failed refresh from an unreachable service.

Run exercises that write data using a separate test client in an isolated lab.
The Dashboard no longer serves the Server Tests page, its run action or its
log download. Existing test logs are left untouched.

Infrastructure monitoring runs outside the Dashboard. Grafana and Prometheus
are links to external tools. The Dashboard neither collects host metrics nor
queries those tools for time series. The existing worker and service checks
remain available independently of those links.

## Persistence and recovery

The deployer supplies MySQL credentials and an `APP_KEY` in private runtime
material and uses an explicit migration job. Laravel defaults to file-backed
sessions and cache unless configured otherwise. Preserve the database, application
key and declared persistent files with the deployment's recovery material; a
Dashboard database backup alone does not recover Besu or IPFS content. Consult
the deployer's current backup and recovery guides for scope and restoration.
