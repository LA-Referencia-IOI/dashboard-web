// Exercise the inline Blade scripts with local DOM and HTTP doubles. No browser dependencies.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function page(view, fetch) {
    const source = fs.readFileSync(__dirname + '/../../resources/views/dashboard/' + view + '.blade.php', 'utf8');
    const script = source.split('<script>').pop().split('</script>')[0]
        .replace(/@json\(route\('[^']+'\)\)/g, "'/test'")
        .replace(/\{\{ route\("[^"]+"\) \}\}/g, '/test');
    const element = () => ({
        value: '', textContent: '', children: [],
        addEventListener(event, callback) { this[event] = callback; },
        append(...nodes) { this.children.push(...nodes); },
        replaceChildren(...nodes) { this.children = nodes; },
        insertRow() { this.row = element(); this.append(this.row); return this.row; },
        insertCell() { return this.cell = element(); },
    });
    const nodes = Object.fromEntries([...source.matchAll(/id="([^"]+)"/g)].map(match => [match[1], element()]));
    const document = {getElementById: id => nodes[id] ??= element(), createElement: element};
    vm.runInNewContext(script, {document, fetch, URLSearchParams});
    return nodes;
}

const response = (data, ok = true) => ({ok, json: async () => data});
const tick = () => new Promise(resolve => setImmediate(resolve));

test('HTTP 503 cannot render as zero failures, healthy workers or a failed RPC', async () => {
    const failed = async () => response({error: 'private upstream error'}, false);
    const list = page('workers/errors', failed);
    const status = page('workers/index', failed);
    const home = page('home/index', failed);
    await tick();
    assert.match(list.summary.textContent, /unavailable/);
    assert.match(list.items.row.cell.textContent, /try again/);
    assert.equal(status.errors.textContent, 'Unavailable');
    assert.equal(status.infrastructure.textContent, 'Unavailable');
    assert.equal(status.refresh.disabled, false);
    assert.equal(home['workers-count'].textContent, 'Unavailable');
    assert.equal(home['processing-count'].textContent, 'Unavailable');
});

test('filter changes discard stale responses and distinguish filtered zero from global totals', async () => {
    const requests = [];
    const list = page('workers/errors', url => new Promise(resolve => requests.push({url, resolve})));
    list.stage.value = 'chain';
    list.authority.value = 'example';
    list.code.value = 'chain_reverted';
    list.apply.click();
    assert.match(requests[1].url, /stage=chain.*authority_id=example.*error_code=chain_reverted/);
    requests[1].resolve(response({summary: {total: 18}, pagination: {page: 1, total: 0, total_pages: 0}, items: []}));
    await tick();
    requests[0].resolve(response({}, false));
    await tick();
    assert.equal(list.summary.textContent, '0 matching permanent failures (18 overall).');
    assert.equal(list.pages.children.length, 0);
    assert.match(list.items.row.cell.textContent, /No matching/);
});

test('pagination uses the applied filters, even when the form has unsaved edits', async () => {
    const urls = [];
    const list = page('workers/errors', async url => {
        urls.push(url);
        return response({summary: {total: 61}, pagination: {page: 1, total: 61, total_pages: 2}, items: [{ark: 'test'}]});
    });
    await tick();
    list.authority.value = 'not-applied';
    await list.pages.children[2].click();
    assert.match(urls[1], /page=2/);
    assert.doesNotMatch(urls[1], /not-applied/);
});

function snapshot(everywhere) {
    return {
        overall: 'ok',
        workers: {replication: {
            alive: true, process_state: 'SLEEPING', wake_in_seconds: 4,
            last_cycle_at: '2026-03-05T12:15:00',
            last_cycle: {observed: 4, advanced: 3, waiting: 1, repaired: 0, transient_deferred: 0, duration_seconds: 0.125},
            replication_metrics: {confirmed_cids: 7, pending_cids: 1, promotions_accepted: 3, batch_latency_ms: 99},
        }},
        workload: {replication: {
            failed: 0, arks_awaiting_durability: 5, maintenance_ready: 99, maintenance_blocked_by: 'metadata_backlog',
            by_stage: {availability: {ready_now: 10, waiting: 3}, replication: {ready_now: 3, waiting: 2}},
        }},
        configuration: {replication: {pin_everywhere: everywhere, publish_after_replicas: 2, target_replicas: 4}},
        errors: {total: 0}, infrastructure: {rpc: {available: true}, storage: {available: true}},
    };
}

function rows(status) {
    const table = status.workers.children[0].children[0].children[1];
    return Object.fromEntries(table.children.filter(tr => tr.children.length === 2)
        .map(tr => tr.children.map(cell => cell.textContent)));
}

test('pin_everywhere separates publication, durability and observed CIDs even during a backlog', async () => {
    const status = page('workers/index', async () => response(snapshot(true)));
    await tick();
    const card = rows(status);
    assert.match(card['Minter policy'], /Cluster pins on all peers/);
    assert.equal(card['Required copies per CID'], '2');
    assert.equal(card['Target copies per CID'], '4');
    assert.equal(card['Availability checks due / scheduled'], '10 / 3');
    assert.equal(card['Durability checks due / scheduled'], '3 / 2');
    assert.equal(card['Awaiting durability confirmation'], '5');
    assert.equal(card['Observed CIDs at target'], '7');
    assert.equal(card['Observed CIDs below target'], '1');
    assert.equal(card['Transient deferrals'], '0');
    assert.equal(card['Permanent failures'], '0');
    assert.equal(card['Promotion requests accepted'], undefined);
    assert.match(card.Process, /Sleeping/);
    assert.doesNotMatch(JSON.stringify(card) + status.overall.textContent, /metadata_backlog|blocked|critical pipeline/);
});

test('finite policy distinguishes requests from confirmations and a reported empty stage from missing data', async () => {
    const data = snapshot(false);
    data.workload.replication.by_stage = {};
    data.workload.replication.arks_awaiting_durability = 0;
    const status = page('workers/index', async () => response(data));
    await tick();
    const card = rows(status);
    assert.match(card['Minter policy'], /Finite replication/);
    assert.equal(card['Promotion requests accepted'], '3');
    assert.equal(card['Awaiting durability confirmation'], '0');
    assert.equal(card['Availability checks due / scheduled'], '0 / 0');
    assert.equal(card['Durability checks due / scheduled'], '0 / 0');
});

test('older status keeps thresholds and reported totals without guessing the policy or stage counts', async () => {
    const data = snapshot(undefined);
    delete data.workload.replication.arks_awaiting_durability;
    delete data.workload.replication.by_stage;
    data.workers.replication.last_cycle_at = null;
    const status = page('workers/index', async () => response(data));
    await tick();
    const card = rows(status);
    assert.equal(card['Minter policy'], 'Policy not reported');
    assert.equal(card['Required copies per CID'], '2');
    assert.equal(card['Awaiting durability confirmation'], '99');
    assert.equal(card['Availability checks due / scheduled'], '—');
    assert.equal(card['Observed CIDs at target'], undefined);
    assert.equal(card.Finished, 'Unavailable');
});

test('status labels stay text and a failed refresh removes the previous cycle', async () => {
    const data = snapshot(true);
    data.workload.replication.waiting_reasons = {'<label>': 2};
    let success = true;
    const status = page('workers/index', async () => response(data, success));
    await tick();
    assert.equal(rows(status)['Why records are waiting'], '<label>: 2');
    success = false;
    await status.refresh.click();
    assert.equal(status.workers.textContent, '');
    assert.equal(status.errors.textContent, 'Unavailable');
    assert.equal(status.refresh.disabled, false);
});

test('Home counts enabled heartbeats separately from overall health and only loads lightweight data', async () => {
    const urls = [];
    const home = page('home/index', async url => {
        urls.push(url);
        return response(url.includes('?') ? {
            overall: 'degraded',
            workers: {
                chain: {enabled: false, alive: false},
                metadata: {enabled: true, alive: true, process_state: 'SLEEPING'},
                replication: {enabled: true, alive: true, process_state: 'PAUSED'},
            },
        } : {count: 1024});
    });
    await tick();
    assert.deepEqual(urls, ['/test?detail=simple', '/test']);
    assert.equal(home['workers-count'].textContent, '2 / 2');
    assert.equal(home['processing-count'].textContent, 'Degraded');
    assert.match(home['workers-card'].className, /card-warning/);
    assert.equal(home['arks-count-display'].textContent, '1,024');
});

test('Home never presents disabled or missing workers as healthy', async () => {
    const disabled = page('home/index', async () => response({overall: 'ok', workers: {chain: {enabled: false}}}));
    const missing = page('home/index', async () => response({overall: 'ok', workers: {}}));
    await tick();
    assert.equal(disabled['workers-count'].textContent, 'None enabled');
    assert.equal(disabled['processing-count'].textContent, 'Disabled');
    assert.equal(missing['processing-count'].textContent, 'Unavailable');
});
