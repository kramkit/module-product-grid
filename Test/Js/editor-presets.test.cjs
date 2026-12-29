const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../view/adminhtml/web/js/editor-presets.js'), 'utf8');

function component(namespace, optionElements, storage) {
    const context = {window: {localStorage: storage}, define: (dependencies, factory) => {
        context.mount = factory((phrase) => phrase);
    }};
    vm.runInNewContext(source, context);

    function eventTarget(properties = {}) {
        const listeners = new Map();

        return Object.assign(properties, {
            addEventListener: (name, listener) => listeners.set(name, listener),
            fire: (name) => listeners.get(name)?.()
        });
    }

    const save = eventTarget();
    const restore = eventTarget();
    const status = {};
    const scope = eventTarget({value: '0'});
    const panel = {
        hidden: true,
        querySelector: (selector) => ({
            '.kk-preset-save': save,
            '.kk-preset-restore': restore,
            '.kk-preset-result': status
        }[selector])
    };
    const form = {
        dataset: {preferenceKey: namespace},
        querySelector: (selector) => selector === '.kk-presets' ? panel : scope,
        querySelectorAll: () => optionElements
    };

    context.mount({}, form);
    return {save, restore, status, scope, panel};
}

function memory() {
    const values = new Map();

    return {
        values,
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value)
    };
}

test('column presets require explicit save and restore and share choices across editor and SKU forms', () => {
    const storage = memory();
    const selection = [
        {tagName: 'INPUT', value: 'category_ids', checked: true},
        {tagName: 'INPUT', value: 'website_ids', checked: false}
    ];
    const editor = component('admin-A', selection, storage);

    assert.equal(storage.values.size, 0);
    assert.equal(editor.restore.disabled, true);
    editor.save.fire('click');
    assert.deepEqual(Array.from(storage.values.values()), ['["category_ids"]']);

    const options = [
        {tagName: 'OPTION', value: 'category_ids', selected: false},
        {tagName: 'OPTION', value: 'special_price', selected: true}
    ];
    const start = component('admin-A', options, storage);

    assert.equal(start.restore.disabled, false);
    assert.deepEqual(options.map((option) => option.selected), [false, true]);
    start.restore.fire('click');
    assert.deepEqual(options.map((option) => option.selected), [true, false]);

    start.scope.value = '12';
    start.scope.fire('change');
    assert.equal(start.restore.disabled, true);
    assert.equal(component('admin-B', options, storage).restore.disabled, true);
});

test('restoring skips forbidden options and saving never replaces a preset with an oversized selection', () => {
    const storage = memory();

    storage.setItem('kramkit.productgrid.columns.v1:admin-A:0', '["category_ids","website_ids","removed"]');
    const categories = {tagName: 'INPUT', value: 'category_ids', checked: false};
    const websites = {tagName: 'INPUT', value: 'website_ids', checked: false, disabled: true};
    const editor = component('admin-A', [categories, websites], storage);

    editor.restore.fire('click');
    assert.equal(categories.checked, true);
    assert.equal(websites.checked, false);
    assert.match(editor.status.textContent, /Unavailable columns were skipped/);

    const oversized = Array.from({length: 17}, (unused, index) => ({
        tagName: 'OPTION', value: 'field' + index, selected: true
    }));
    const start = component('admin-A', oversized, storage);

    start.save.fire('click');
    assert.match(start.status.textContent, /up to 16/);
    assert.deepEqual(Array.from(storage.values.values()), ['["category_ids","website_ids","removed"]']);
});

test('blocked browser storage does not prevent use of the column form', () => {
    const storage = {getItem() { throw new Error('blocked'); }};
    const editor = component('admin-A', [{tagName: 'INPUT', value: 'category_ids', checked: false}], storage);

    assert.equal(editor.panel.hidden, false);
    assert.equal(editor.save.disabled, true);
    assert.equal(editor.restore.disabled, true);
    assert.match(editor.status.textContent, /unavailable/);
});
