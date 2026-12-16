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

test('report filters wait for custom date changes and submit selections', () => {
    let submissions = 0;
    const dirty = new Set();
    const date = { value: '2026-01-01', validity: { valid: true }, matches: selector => selector === 'input[data-ui-date]', addEventListener(_type, fn) { this.change = fn; } };
    const end = { value: '2026-01-31', validity: { valid: true }, matches: () => true, addEventListener(_type, fn) { this.change = fn; } };
    const select = { matches: () => false, addEventListener(_type, fn) { this.change = fn; } };
    const form = {
        classList: { add(value) { dirty.add(value); } },
        matches: selector => selector === '[data-report-filters]',
        querySelector(selector) { return selector === '[name="start"]' ? date : selector === '[name="end"]' ? end : null; },
        querySelectorAll(selector) { return selector.startsWith('select,') ? [date, end, select] : []; },
        checkValidity: () => true, requestSubmit() { submissions++; },
    };
    const document = {
        documentElement: { classList: { add() {} } }, body: { dataset: {} },
        querySelector(selector) { return selector === '.toast-region' ? { setAttribute() {}, querySelector() { return null; } } : null; },
        querySelectorAll(selector) { return selector === 'form[data-auto-submit]' ? [form] : []; },
        getElementById() { return null; }, addEventListener() {},
    };
    vm.runInNewContext(script, { document, location: { href: 'https://example.test/reports' }, URL });
    date.change();
    assert.equal(submissions, 0);
    assert.equal(dirty.has('is-dirty'), true);
    select.change();
    assert.equal(submissions, 1);
});

test('activity period can change even when custom dates are invalid', () => {
    let submissions = 0;
    const start = { name: 'start', value: '2026-02-01', disabled: false, validity: { valid: true } };
    const end = { name: 'end', value: '2026-01-01', disabled: false, validity: { valid: true } };
    const period = { name: 'period', addEventListener(_type, fn) { this.change = fn; } };
    const form = {
        matches: selector => selector === '[data-activity-filters]',
        querySelector(selector) { return selector === '[name="start"]' ? start : selector === '[name="end"]' ? end : null; },
        querySelectorAll(selector) { return selector.startsWith('select,') ? [period] : selector.startsWith('[name="year_choice"]') ? [start, end] : []; },
        checkValidity: () => true, requestSubmit() { submissions++; },
    };
    const document = {
        documentElement: { classList: { add() {} } }, body: { dataset: {} },
        querySelector(selector) { return selector === '.toast-region' ? { setAttribute() {}, querySelector() { return null; } } : null; },
        querySelectorAll(selector) { return selector === 'form[data-auto-submit]' ? [form] : []; },
        getElementById() { return null; }, addEventListener() {},
    };
    vm.runInNewContext(script, { document, location: { href: 'https://example.test/activity' }, URL });
    period.change();
    assert.equal(submissions, 1);
    assert.equal(start.disabled, true);
    assert.equal(end.disabled, true);
});
