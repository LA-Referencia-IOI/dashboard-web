@extends('adminlte::page')

@section('title', 'Workers')

@section('content_header')
    <h1><i class="fas fa-cogs mr-2"></i>Workers <button class="btn btn-sm btn-outline-secondary ml-2" id="refresh"><i class="fas fa-sync-alt"></i> Refresh</button></h1>
@stop

@section('content')
    <div id="overall" class="alert d-none"></div>
    <div class="row" id="workers"><div class="col-12 text-center py-4"><i class="fas fa-spinner fa-spin fa-2x"></i></div></div>
    <div class="row">
        <div class="col-md-6"><div class="card card-dark"><div class="card-header"><h3 class="card-title">Infrastructure</h3></div><div class="card-body" id="infrastructure">Loading…</div></div></div>
        <div class="col-md-6"><div class="card card-dark"><div class="card-header"><h3 class="card-title">Permanent failures</h3></div><div class="card-body" id="errors">Loading…</div></div></div>
    </div>
@stop

@push('js')
<script>
const url = '{{ route("workers.apiData") }}?detail=full';
const number = value => Number.isFinite(value) ? new Intl.NumberFormat('en').format(value) : '—';
const seconds = value => Number.isFinite(value) ? Math.round(value) + ' s' : '—';
function when(value) {
    if (!value) return '—';
    const date = new Date(value);
    return Number.isFinite(date.getTime()) ? date.toLocaleTimeString() : '—';
}

// Render all upstream values as text, including state labels and wait reasons.
function element(tag, classes, text) {
    const node = document.createElement(tag);
    node.className = classes;
    if (text !== undefined) node.textContent = text;
    return node;
}
function row(table, label, value) {
    const tr = table.insertRow();
    tr.append(element('th', 'w-50', label), element('td', 'text-break', value));
}
function section(table, label) {
    const heading = element('th', 'bg-dark text-white small', label);
    heading.colSpan = 2;
    table.insertRow().append(heading);
}
function processText(process) {
    if (process.stalled_suspected) return 'No progress in recent attempts. Check dependencies and failures.';
    switch (process.process_state) {
        case 'SLEEPING': return 'Sleeping. Next wake in ' + seconds(process.wake_in_seconds);
        case 'PAUSED': return 'Paused: ' + (process.pause_reason || 'dependency unavailable');
        case 'RUNNING': return 'Executing a worker cycle';
        default: return process.process_state;
    }
}

function policyText(everywhere) {
    if (everywhere === true) return 'pin_everywhere · Cluster pins on all peers. Minter checks copies even during minting.';
    if (everywhere === false) return 'Finite replication · Minter checks copies during minting. It can request more replicas when critical work clears.';
    return 'Policy not reported';
}

// Minter groups rows by stage. An omitted group in a reported breakdown is empty.
function stageCounts(stages, name) {
    if (!stages || typeof stages !== 'object' || Array.isArray(stages)) return '—';
    if (!(name in stages)) return '0 / 0';
    const stage = stages[name] || {};
    return number(stage.ready_now) + ' / ' + number(stage.waiting);
}

function replicationRows(table, work, policy) {
    row(table, 'Minter policy', policyText(policy.pin_everywhere));
    section(table, 'Before publication · ARKs');
    row(table, 'Required copies per CID', number(policy.publish_after_replicas));
    row(table, 'Availability checks due / scheduled', stageCounts(work.by_stage, 'availability'));
    row(table, 'Availability pressure', work.availability_pressure || '—');
    section(table, 'After publication · ARKs');
    row(table, 'Target copies per CID', number(policy.target_replicas));
    // Pending confirmation does not tell us how many peers actually lack blocks.
    row(table, 'Awaiting durability confirmation', number(work.arks_awaiting_durability ?? work.maintenance_ready));
    row(table, 'Durability checks due / scheduled', stageCounts(work.by_stage, 'replication'));
}

function lastCycle(table, process, replication, policy) {
    section(table, 'Last cycle');
    if (!process.last_cycle || process.last_cycle_at === null) {
        row(table, 'Finished', 'Unavailable');
        return;
    }
    const cycle = process.last_cycle;
    row(table, 'Finished', when(process.last_cycle_at));
    row(table, 'ARKs observed / advanced / waiting / repaired',
        [cycle.observed, cycle.advanced, cycle.waiting, cycle.repaired].map(number).join(' / '));
    row(table, 'Duration', Number.isFinite(cycle.duration_seconds) ? cycle.duration_seconds.toFixed(3) + ' s' : '—');
    if (!replication) {
        row(table, 'Failed', number(cycle.failed));
        return;
    }
    const metrics = process.replication_metrics || {};
    row(table, 'Transient deferrals', number(cycle.transient_deferred));
    row(table, 'Observed CIDs at target', number(metrics.confirmed_cids));
    row(table, 'Observed CIDs below target', number(metrics.pending_cids));
    if (policy.pin_everywhere === false) {
        row(table, 'Promotion requests accepted', number(metrics.promotions_accepted));
    }
    row(table, 'Batch latency (ms)', number(metrics.batch_latency_ms));
}

function workerCard(name, process, work, policy) {
    const state = process.process_state;
    const color = {RUNNING:'success', STARTING:'info', SLEEPING:'info', PAUSED:'warning', DOWN:'danger'}[state] || 'secondary';
    const column = element('div', 'col-md-4');
    const card = element('div', 'card card-' + color);
    const header = element('div', 'card-header');
    header.append(element('h3', 'card-title', name.charAt(0).toUpperCase() + name.slice(1)),
        element('span', 'badge float-right badge-' + color, state));
    const table = element('table', 'table table-sm table-striped mb-0');
    row(table, 'Process', processText(process));
    row(table, 'Alive', process.alive ? 'yes' : 'no');
    row(table, 'Heartbeat age', seconds(process.heartbeat_age_seconds));
    row(table, 'No-progress cycles', number(process.no_progress_cycles));
    if (name === 'replication') {
        replicationRows(table, work, policy);
    } else {
        row(table, 'Ready now', number(work.ready_now));
        row(table, 'Waiting', number(work.waiting));
        row(table, 'Oldest wait', seconds(work.oldest_wait_seconds));
        row(table, 'Next action', when(work.next_action_at));
    }
    const reasons = Object.entries(work.waiting_reasons || {}).map(([reason, count]) => reason + ': ' + number(count));
    row(table, 'Why records are waiting', reasons.join(', ') || '—');
    row(table, 'Permanent failures', number(work.failed));
    lastCycle(table, process, name === 'replication', policy);
    card.append(header, table);
    column.append(card);
    return column;
}

function render(data) {
    const overall = document.getElementById('overall');
    const cls = {ok: 'success', degraded: 'warning', down: 'danger'}[data.overall];
    overall.className = 'alert alert-' + cls;
    overall.textContent = 'Worker health: ' + data.overall;
    const policy = data.configuration?.replication || {};
    const cards = Object.entries(data.workers).map(([name, process]) =>
        workerCard(name, process, data.workload[name], policy));
    document.getElementById('workers').replaceChildren(...cards);

    const {rpc, storage} = data.infrastructure;
    const infrastructure = document.getElementById('infrastructure');
    const height = Number.isFinite(rpc.block_number) ? ' · block #' + number(rpc.block_number) : '';
    const peers = Number.isFinite(storage.available_peers) ? ' · ' + number(storage.available_peers) + ' peers' : '';
    infrastructure.replaceChildren(
        element('p', '', 'RPC: ' + (rpc.available ? 'available' : 'unavailable') + height),
        element('p', 'mb-0', 'Storage: ' + (storage.available ? 'available' : 'unavailable') + peers));
    if (storage.duplicate_ipfs_peer_ids) {
        infrastructure.append(element('p', 'text-danger', 'Invalid topology: Cluster peers share a Kubo identity.'));
    }
    document.getElementById('errors').textContent = number(data.errors.total) + ' records require administrative review.';
}
async function load(refresh = false) {
    const button = document.getElementById('refresh');
    button.disabled = true;
    try {
        const response = await fetch(url + (refresh ? '&refresh=1' : ''), {headers: {Accept: 'application/json'}});
        if (!response.ok) throw new Error();
        render(await response.json());
    } catch {
        const overall = document.getElementById('overall');
        overall.className = 'alert alert-warning';
        overall.textContent = 'Worker status unavailable. Try refreshing in a moment.';
        document.getElementById('workers').textContent = '';
        document.getElementById('infrastructure').textContent = 'Unavailable';
        document.getElementById('errors').textContent = 'Unavailable';
    } finally {
        button.disabled = false;
    }
}
document.getElementById('refresh').addEventListener('click', () => load(true));
load();
</script>
@endpush
