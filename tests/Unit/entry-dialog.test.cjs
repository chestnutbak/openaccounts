'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', '..', 'src', 'Http', 'entry.js'), 'utf8');

function setup(hasDialog = true) {
    let click;
    let close;
    const dialog = {
        open: false,
        showModal() { this.open = true; },
        close() { this.open = false; },
        querySelector() { return { addEventListener(_type, handler) { close = handler; } }; },
    };
    const opener = { addEventListener(_type, handler) { click = handler; } };
    const document = {
        getElementById(id) { return hasDialog && id === 'entry-dashboard-dialog' ? dialog : null; },
        querySelectorAll(selector) { return selector === '[data-entry-editor-open]' ? [opener] : []; },
    };
    vm.runInNewContext(script, { document });
    const fire = (options = {}) => {
        const event = {
            button: 0, ctrlKey: false, metaKey: false, shiftKey: false, altKey: false,
            defaultPrevented: false,
            preventDefault() { this.defaultPrevented = true; },
            ...options,
        };
        click(event);
        return event;
    };
    return { dialog, fire, close: () => close() };
}

test('dashboard customization opens and closes its modal', () => {
    const { dialog, fire, close } = setup();
    assert.equal(fire().defaultPrevented, true);
    assert.equal(dialog.open, true);
    close();
    assert.equal(dialog.open, false);
});

test('modified clicks and unavailable dialogs retain the fallback link', () => {
    for (const options of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 }]) {
        const { dialog, fire } = setup();
        assert.equal(fire(options).defaultPrevented, false);
        assert.equal(dialog.open, false);
    }
    assert.equal(setup(false).fire().defaultPrevented, false);
});

test('changing a valid dashboard period submits the filter', () => {
    let change;
    let submitted = 0;
    const form = {
        addEventListener(_type, handler) { change = handler; },
        checkValidity() { return true; },
        requestSubmit() { submitted++; },
    };
    const document = {
        getElementById() { return null; },
        querySelectorAll(selector) { return selector === '[data-entry-period]' ? [form] : []; },
    };
    vm.runInNewContext(script, { document });
    change();
    assert.equal(submitted, 1);
});
