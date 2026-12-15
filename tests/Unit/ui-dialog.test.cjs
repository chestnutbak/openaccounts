'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', '..', 'src', 'Http', 'ui.js'), 'utf8');

function setup({ link = true, target = true } = {}) {
    let click;
    const menu = { open: true };
    const dialog = { open: false, showModal() { this.open = true; } };
    const opener = {
        dataset: { openDialog: 'money-in' },
        addEventListener(type, handler) { if (type === 'click') click = handler; },
        matches(selector) { return link && selector === 'a[href]'; },
        closest(selector) { return selector === '.action-menu' ? menu : null; },
    };
    const region = { setAttribute() {}, querySelector() { return null; } };
    const document = {
        documentElement: { classList: { add() {} } },
        body: { dataset: {} },
        querySelector(selector) { return selector === '.toast-region' ? region : null; },
        querySelectorAll(selector) { return selector === '[data-open-dialog]' ? [opener] : []; },
        getElementById(id) { return target && id === 'money-in' ? dialog : null; },
        addEventListener() {},
    };
    vm.runInNewContext(script, { document, location: { href: 'https://example.test/reports' }, URL });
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
    return { fire, dialog, menu };
}

test('ordinary link click opens the dialog without following the fallback URL', () => {
    const { fire, dialog, menu } = setup();
    assert.equal(fire().defaultPrevented, true);
    assert.equal(dialog.open, true);
    assert.equal(menu.open, false);
});

test('modified link clicks and missing dialogs retain native navigation', () => {
    for (const options of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 }]) {
        const { fire, dialog, menu } = setup();
        assert.equal(fire(options).defaultPrevented, false);
        assert.equal(dialog.open, false);
        assert.equal(menu.open, true);
    }
    const missing = setup({ target: false });
    assert.equal(missing.fire().defaultPrevented, false);
});

test('button openers still open their dialog', () => {
    const { fire, dialog } = setup({ link: false });
    assert.equal(fire().defaultPrevented, true);
    assert.equal(dialog.open, true);
});
