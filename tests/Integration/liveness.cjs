const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const blade = fs.readFileSync(__dirname + '/../../resources/views/dashboard/liveness.blade.php', 'utf8');
const script = blade.split('<script type="module">')[1].split('</script>')[0]
    .replace("@json(route('tests.check_apis'))", "'/admin/check'")
    .replace('@json(csrf_token())', "'csrf'");
const tick = () => new Promise(resolve => setImmediate(resolve));

function page(fetch) {
    const button = {addEventListener(event, callback) { this[event] = callback; }};
    const rows = ['rpc', 'store', 'admin'].map(probe => ({
        dataset: {probe}, status: {}, code: {}, time: {}, message: {},
        querySelector(selector) { return this[selector.split('"')[1]]; }
    }));
    const document = {getElementById: () => button, querySelectorAll: () => rows};
    vm.runInNewContext(script, {document, fetch});
    return {button, rows};
}

test('degraded HTTP 200, missing configuration and a missing result remain distinct', async () => {
    const calls = [];
    const {button, rows} = page(async (url, options) => {
        calls.push([url, options.method, options.headers['X-CSRF-TOKEN']]);
        return {ok: true, json: async () => [
            {env: 'store', status: 'warning', message: 'Not configured', code: '-', time_ms: 0},
            {env: 'rpc', status: 'warning', message: 'Dependency unavailable', code: 200, time_ms: 0}
        ]};
    });
    await button.click();
    await tick();
    assert.deepEqual(calls, [['/admin/check', 'POST', 'csrf']]);
    assert.deepEqual(rows.map(row => row.status.textContent), ['Degraded', 'Not configured', 'Unavailable']);
    assert.equal(rows[0].code.textContent, 200);
    assert.equal(rows[0].time.textContent, '0 ms');
    assert.equal(rows[1].time.textContent, '-');
    assert.equal(button.disabled, false);
});

test('failed refresh clears stale results and supports a subsequent successful retry', async () => {
    const success = {ok: true, json: async () => [
        {env: 'rpc', status: 'error', message: 'JSON-RPC error -32603', code: 200, time_ms: 12},
        {env: 'store', status: 'offline', message: 'Connection failed', code: '-', time_ms: 9},
        {env: 'admin', status: 'online', message: 'Connected', code: 200, time_ms: 2}
    ]};
    const replies = [success, {ok: false}, {ok: true, json: async () => 'login'}, success];
    const {button, rows} = page(async () => replies.shift());
    await tick();
    assert.deepEqual(rows.map(row => row.status.textContent), ['Error', 'Unreachable', 'Online']);
    for (let i = 0; i < 2; i++) {
        await button.click();
        assert.equal(button.disabled, false);
        for (const row of rows) {
            assert.equal(row.status.textContent, 'Unavailable');
            assert.equal(row.code.textContent, '-');
            assert.equal(row.time.textContent, '-');
        }
    }
    await button.click();
    assert.equal(rows[0].message.textContent, 'JSON-RPC error -32603');
    assert.equal(rows[2].status.textContent, 'Online');
});
