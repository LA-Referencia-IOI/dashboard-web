const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const blade = fs.readFileSync(__dirname + '/../../resources/views/dashboard/authority/partials/pid-batch.blade.php', 'utf8');
const script = blade.split('<script type="module">')[1].split('</script>')[0];

function page(confirmed, fetch) {
    const rows = ['a', 'b', 'c'].map(name => ({dataset: {ark: 'ark:12345/' + name}, cells: [{}, {}, {}]}));
    const nodes = {
        'pid-run': {dataset: {url: '/admin/step'}, addEventListener(event, callback) { this[event] = callback; }},
        'pid-close': {elements: {token: {value: 'first'}, _token: {value: 'csrf'}}},
        'pid-items': {rows},
        'pid-notice': {},
        'pid-count': {textContent: String(confirmed)}
    };
    let reloads = 0;
    vm.runInNewContext(script, {
        document: {getElementById: id => nodes[id]},
        fetch,
        window: {location: {reload() { reloads++; }}}
    });
    return {nodes, rows, click: nodes['pid-run'].click, reloads: () => reloads};
}

test('resume starts at the saved cursor, uses fresh tokens and ignores double clicks', async () => {
    const calls = [];
    const screen = page(1, async (url, options) => {
        calls.push([url, options.method, options.headers['X-CSRF-TOKEN'], JSON.parse(options.body)]);
        return {ok: true, json: async () => calls.length === 1
            ? {ark: 'ark:12345/b', status: 'already_at_destination', token: 'next'}
            : {ark: 'ark:12345/c', status: 'transferred', token: 'final', transaction_hash: 'hash'}};
    });
    assert.equal(calls.length, 0);
    await Promise.all([screen.click(), screen.click()]);
    assert.deepEqual(calls, [
        ['/admin/step', 'POST', 'csrf', {token: 'first'}],
        ['/admin/step', 'POST', 'csrf', {token: 'next'}]
    ]);
    assert.equal(screen.rows[1].cells[1].textContent, 'Already at destination');
    assert.equal(screen.rows[2].cells[2].textContent, 'hash');
    assert.equal(screen.nodes['pid-count'].textContent, '3');
    assert.equal(screen.reloads(), 1);
});

test('an unconfirmed result stops the sequence and reads the saved batch', async () => {
    let calls = 0;
    const screen = page(0, async () => {
        calls++;
        return {ok: true, json: async () => ({status: 'unconfirmed', ark: 'ark:12345/a', token: 'next'})};
    });
    await screen.click();
    assert.equal(calls, 1);
    assert.equal(screen.nodes['pid-count'].textContent, '0');
    assert.equal(screen.reloads(), 1);
});

test('network loss, stale tabs and mismatched PIDs require a fresh read before another click', async () => {
    for (const fetch of [
        async () => { throw new Error('lost'); },
        async () => ({ok: false, status: 409}),
        async () => ({ok: true, json: async () => ({status: 'transferred', ark: 'wrong', token: 'next'})})
    ]) {
        let calls = 0;
        const screen = page(0, () => { calls++; return fetch(); });
        await screen.click();
        await screen.click();
        assert.equal(calls, 1);
        assert.equal(screen.reloads(), 0);
        assert.match(screen.nodes['pid-notice'].textContent, /Refresh/);
    }
});
