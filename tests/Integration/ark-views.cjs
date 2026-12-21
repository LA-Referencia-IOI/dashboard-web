const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const blade = fs.readFileSync(__dirname + '/../../resources/views/dashboard/arks/index.blade.php', 'utf8');
const script = blade.split('<script type="module">')[1].split('</script>')[0]
    .replace(/@json\(route\('arks.api.(\w+)'\)\)/g, "'/$1'");
const tick = () => new Promise(resolve => setImmediate(resolve));
const reply = (data, status = 200) => ({status, ok: status === 200, json: async () => data, text: async () => data});
const ark = {pid: 'ark:12345/item', naan: '12345', url: 'https://example.org/item', owner: 'wallet', cid: 'first-l1'};

// Only model the table and modal operations used by the actual Blade script.
async function page(fetch) {
    const element = () => ({
        children: [],
        addEventListener(name, callback) { this[name] = callback; },
        append(child) { this.children.push(child); },
        replaceChildren(...children) { this.children = children; },
        insertRow() { const row = element(); this.append(row); return row; },
        insertCell() { const cell = element(); this.append(cell); return cell; },
    });
    const nodes = {};
    const document = {getElementById: id => nodes[id] ??= element(), createElement: element};
    vm.runInNewContext(script, {document, fetch, URL, $: () => ({modal() {}})});
    await tick();
    return {rows: nodes['arks-table-body'].children, nodes};
}

test('recent list distinguishes an unavailable API from a valid empty result', async () => {
    const failed = await page(async () => reply({detail: 'private'}, 503));
    assert.match(failed.rows[0].children[0].textContent, /unavailable/);
    const empty = await page(async () => reply({arks: []}));
    assert.match(empty.rows[0].children[0].textContent, /No recent ARK creation events/);
});

test('events show creation values once and only link to HTTP targets', async () => {
    const {rows} = await page(async () => reply({arks: [ark, {...ark, url: 'javascript:alert(1)'}]}));
    const cells = rows[0].children;
    assert.equal(cells.length, 6);
    assert.equal(cells[0].textContent, ark.pid);
    assert.equal(cells[3].children[0].href, ark.url);
    assert.equal(cells[3].children[0].rel, 'noopener noreferrer');
    assert.equal(cells[4].textContent, ark.cid);
    assert.equal(rows[1].children[3].children.length, 0);
});

test('metadata errors are not displayed as documents', async () => {
    const errors = [404, 503];
    const {rows, nodes} = await page(async url => url.startsWith('/recent')
        ? reply({arks: [ark]}) : reply('private', errors.shift()));
    const button = rows[0].children[5].children[0];
    await button.click();
    assert.match(nodes.metadataContent.textContent, /not found/);
    await button.click();
    assert.match(nodes.metadataContent.textContent, /try again/);
});

test('only the last selected ARK may update the modal, using literal metadata text', async () => {
    const requests = [];
    const {rows, nodes} = await page(url => url.startsWith('/recent')
        ? reply({arks: [ark, {...ark, pid: 'ark:12345/next'}]})
        : new Promise(resolve => requests.push({url, resolve})));
    const [first, second] = rows.map(row => row.children[5].children[0].click());
    assert.equal(requests[1].url, '/metadata?pid=ark%3A12345%2Fnext');
    requests[1].resolve(reply('<title>São 📘</title>'));
    await second;
    requests[0].resolve(reply('late response'));
    await first;
    assert.match(nodes.metadataModalLabel.textContent, /ark:12345\/next/);
    assert.equal(nodes.metadataContent.textContent, '<title>São 📘</title>');
    assert.equal(nodes.metadataContent.innerHTML, undefined);
});
