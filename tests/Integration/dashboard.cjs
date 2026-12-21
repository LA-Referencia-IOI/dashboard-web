const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync(__dirname + '/../../public/assets/js/dashboard.js', 'utf8');

function page() {
    const handlers = {};
    const form = {removeAttribute(key) { delete this[key]; }};
    const label = {};
    const submit = {disabled: true};
    const nodes = {form, '#delete-label': label, 'button[type="submit"]': submit};
    const dialog = {
        querySelector: key => nodes[key],
        on(name, callback) {
            assert.equal(handlers[name], undefined);
            handlers[name] = callback.bind(this);
            return this;
        },
    };
    const calls = {};
    function $(selector) {
        if (typeof selector === 'function') return selector();
        if (selector === '#confirm-delete') return dialog;
        if (selector === 'meta[name="csrf-token"]') return {attr: () => 'test-token'};
        if (selector === 'body') return {data: () => '/admin/dashboard/settings/change-menu'};
        if (selector === 'form.areyousure') return {areYouSure: options => calls.warning = options.message};
        if (selector === '[data-toggle="tooltip"]') return {tooltip() {}};
        assert.fail(selector);
    }
    $.ajaxSetup = options => calls.token = options.headers['X-CSRF-TOKEN'];
    $.post = url => calls.post = url;
    const context = {$};
    vm.runInNewContext(script, context);
    return {handlers, form, label, submit, calls, context};
}

test('cancel and reopen bind only the second target and display its label as text', () => {
    const {handlers, form, label, submit} = page();
    const open = (id, name) => handlers['show.bs.modal']({
        relatedTarget: {dataset: {deleteUrl: '/users/' + id, deleteLabel: name}},
    });
    open(1, 'First');
    assert.equal(form.action, '/users/1');
    handlers['hidden.bs.modal']();
    assert.equal(form.action, undefined);
    assert.equal(label.textContent, '');
    assert.equal(submit.disabled, true);
    open(2, '<second>');
    assert.equal(form.action, '/users/2');
    assert.equal(label.textContent, '<second>');
    assert.equal(label.innerHTML, undefined);
    assert.equal(submit.disabled, false);
});

test('a missing trigger cannot open an actionable dialog', () => {
    const {handlers, form, submit} = page();
    let prevented = false;
    handlers['show.bs.modal']({preventDefault() { prevented = true; }});
    assert.equal(prevented, true);
    assert.equal(form.action, undefined);
    assert.equal(submit.disabled, true);
});

test('unsaved changes and menu updates still use the shared page script', () => {
    const {context, calls} = page();
    context.changeMenu();
    assert.match(calls.warning, /unsaved changes/);
    assert.equal(calls.token, 'test-token');
    assert.equal(calls.post, '/admin/dashboard/settings/change-menu');
});
