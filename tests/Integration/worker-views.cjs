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
        insertRow() { return this.row = element(); },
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
