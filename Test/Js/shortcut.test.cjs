const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const file = path.join(__dirname, '../../view/adminhtml/web/js/shortcut.js');
const actionType = 'kramkit_bulk_edit';

function stubShortcut({allowed = true, stored = null} = {}) {
    const calls = [];
    const listeners = {};
    const toggle = {
        checked: false,
        addEventListener(type, handler) {
            listeners[type] = handler;
        }
    };
    const element = {
        hidden: true,
        querySelector: () => toggle
    };
    const actions = {
        getAction: (type) => allowed && type === actionType,
        getSelections: () => ({total: 2}),
        applyAction(type) {
            calls.push(type);
        }
    };
    const registry = {
        get(name, callback) {
            assert.equal(name, 'product_listing.product_listing.listing_top.listing_massaction');
            callback(actions);
        }
    };
    const sandbox = {
        define(dependencies, factory) {
            assert.equal(dependencies[0], 'uiRegistry');
            factory(registry)({}, element);
        },
        window: {
            sessionStorage: {
                getItem: () => stored,
                setItem(key, value) {
                    assert.equal(key, 'kramkit.productgrid.shortcut');
                    stored = value;
                }
            }
        },
        document: {
            addEventListener(type, handler) {
                listeners[type] = handler;
            }
        }
    };

    vm.runInNewContext(fs.readFileSync(file, 'utf8'), sandbox);

    return {
        calls,
        element,
        getStored: () => stored,
        toggle,
        listeners
    };
}

function event(overrides = {}) {
    return {
        altKey: true,
        shiftKey: true,
        code: 'KeyE',
        target: {closest: () => null},
        preventDefault() {
            this.defaultPrevented = true;
        },
        ...overrides
    };
}

test('the native action is invoked only after explicit opt-in', () => {
    const shortcut = stubShortcut();
    const initial = event();
    const optedIn = event();

    assert.equal(shortcut.element.hidden, false);
    shortcut.listeners.keydown(initial);
    assert.deepEqual(shortcut.calls, []);
    assert.equal(initial.defaultPrevented, undefined);
    shortcut.toggle.checked = true;
    shortcut.listeners.change();
    shortcut.listeners.keydown(optedIn);
    assert.deepEqual(shortcut.calls, [actionType]);
    assert.equal(shortcut.getStored(), '1');
    assert.equal(optedIn.defaultPrevented, true);
});

test('the shortcut leaves text entry and normal keys available', () => {
    const shortcut = stubShortcut({stored: '1'});

    shortcut.listeners.keydown(event({target: {closest: () => true}}));
    shortcut.listeners.keydown(event({shiftKey: false}));
    shortcut.listeners.keydown(event({repeat: true}));
    assert.deepEqual(shortcut.calls, []);
});

test('the shortcut stays hidden when the native action is unavailable', () => {
    const shortcut = stubShortcut({allowed: false, stored: '1'});

    assert.equal(shortcut.element.hidden, true);
    assert.equal(shortcut.listeners.keydown, undefined);
});
