const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const file = path.join(__dirname, '../../view/adminhtml/web/js/editor-state.js');
let editor;

vm.runInThisContext(`(function (define) { ${fs.readFileSync(file, 'utf8')} })`)((dependencies, factory) => {
    editor = factory();
});

test('an inherited value remains unchanged until explicitly overridden', () => {
    const name = editor.cell('Café 日本', 'Café 日本', true, false);

    assert.equal(editor.change(name), null);
    editor.enter(name, 'Café d’été');
    assert.equal(editor.change(name), 'Café d’été');
    editor.enter(name, 'Café 日本');
    assert.equal(editor.change(name), null);
    editor.toggleInheritance(name);
    assert.equal(editor.change(name), 'Café 日本');
    editor.toggleInheritance(name);
    assert.equal(editor.change(name), null);
});

test('clear override is distinct from an explicit empty value', () => {
    const promotion = editor.cell('12.00', '12.00', false, false);

    editor.enter(promotion, '');
    assert.equal(editor.change(promotion), '');
    editor.toggleInheritance(promotion);
    assert.equal(editor.change(promotion), editor.inheritValue);
    editor.toggleInheritance(promotion);
    assert.equal(editor.change(promotion), null);
});

test('a reopened draft restores resets and identical-value overrides', () => {
    assert.equal(editor.change(editor.cell('250.00', editor.inheritValue, false, true)), editor.inheritValue);
    assert.equal(editor.change(editor.cell('Warenkorb', 'Warenkorb', true, true)), 'Warenkorb');
    assert.equal(editor.change(editor.cell('1', '2', null, true)), '2');
});

test('pasting a value can create an explicit override without changing its effective value', () => {
    const name = editor.cell('Mug', 'Mug', true, false);

    editor.enter(name, 'Mug', true);
    assert.equal(editor.change(name), 'Mug');
    editor.reset(name);
    assert.equal(editor.change(name), null);
});

test('navigation can skip a read-only cell without wrapping to a different row', () => {
    const grid = [
        ['name-1', null, 'status-1'],
        ['name-2', 'price-2', 'status-2']
    ];

    assert.equal(editor.next(grid, [0, 0], 'ArrowRight'), 'status-1');
    assert.equal(editor.next(grid, [0, 0], 'ArrowDown'), 'name-2');
    assert.equal(editor.next(grid, [0, 0], 'ArrowLeft'), null);
    assert.equal(editor.next(grid, [0, 0], 'ArrowUp'), null);
});

test('a range is ordered from its anchor and rejects read-only gaps and mixed fields', () => {
    const grid = [
        ['name-1', 'price-1'],
        ['name-2', null],
        ['name-3', 'price-3']
    ];

    assert.deepEqual(editor.range(grid, [2, 0], [0, 0]), ['name-3', 'name-2', 'name-1']);
    assert.equal(editor.range(grid, [0, 1], [2, 1]), null);
    assert.equal(editor.range(grid, [0, 1], [2, 0]), null);
});

test('the membership picker accepts canonical IDs without changing its chosen operation', () => {
    assert.deepEqual(Array.from(editor.membershipIds('category_ids', ' 003, 4294967295, 3 ')), ['3', '4294967295']);
    assert.deepEqual(Array.from(editor.membershipIds('website_ids', '65535,1')), ['65535', '1']);
    assert.deepEqual(Array.from(editor.membershipIds('website_ids', '')), []);
    for (const input of ['0', '65536', '+3', '-3', '1,', '1.5', '1e2', '00000000003']) {
        assert.equal(editor.membershipIds('website_ids', input), null);
    }
    assert.equal(editor.membershipIds('category_ids', '4294967296'), null);
});
