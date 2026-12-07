// The import detail page reloads itself while a run goes on from it (meta aa-import-reload), but not
// while a field of the page is changed and not sent - the reload would lose it; it tries again later.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import fs from 'node:fs';

const code = fs.readFileSync(new URL('../../javascript/dataimport.js', import.meta.url), 'utf8');

class HTMLSelectElement {
    constructor(options) {
        this.options = options;
    }

    closest() {
        return null;
    }
}

/** a field outside the live parts of the page, or inside one ($within: the selector it is in) */
const field = (props, within = null) => ({...props, closest: (sel) => ((within && sel.includes(within)) ? {} : null)});

/** runs the page script over $fields and fires its first timer: whether it reloaded, and the timers left */
const firstTick = (fields, meta = {content: '5'}) => {
    let reloaded = false;
    const timers = [];
    vm.runInNewContext(code, {
        HTMLSelectElement,
        HTMLFormElement: class {},
        Element: class {},
        document: {
            readyState: 'complete', visibilityState: 'visible', addEventListener() {}, getElementById: () => null,
            querySelector: (sel) => ((sel === 'meta[name="aa-import-reload"]') ? meta : null),
            querySelectorAll: (sel) => (sel.includes('input') ? fields : []),
        },
        window: {addEventListener() {}},
        location: {hash: '', reload: () => { reloaded = true; }},
        setTimeout: (f, ms) => timers.push([f, ms]),
    });
    timers.shift()?.[0]();
    return {reloaded, timers};
};

test('reloads a page whose fields are as loaded', () => {
    assert.equal(firstTick([field({type: 'text', value: 'a', defaultValue: 'a'}), field({type: 'hidden', value: 'x', defaultValue: ''})]).reloaded, true);
});

test('a name being typed waits for the next try', () => {
    const {reloaded, timers} = firstTick([field({type: 'text', value: 'Import 2', defaultValue: 'Import'})]);
    assert.equal(reloaded, false);
    assert.deepEqual(timers.map(([, ms]) => ms), [5000]);
});

test('a checkbox switched waits', () => {
    assert.equal(firstTick([field({type: 'checkbox', checked: true, defaultChecked: false})]).reloaded, false);
});

test('fields of a live part or of a filter do not hold the reload', () => {
    assert.equal(firstTick([field({type: 'text', value: 'x', defaultValue: ''}, '[data-aa-live]')]).reloaded, true);
    assert.equal(firstTick([field({type: 'search', value: 'praha', defaultValue: ''}, '[data-aa-filter]')]).reloaded, true);
});

test('a select: another option chosen waits; one with no option marked, empty or as loaded does not', () => {
    const option = (selected, defaultSelected) => ({selected, defaultSelected});
    assert.equal(firstTick([new HTMLSelectElement([option(false, true), option(true, false)])]).reloaded, false);
    assert.equal(firstTick([new HTMLSelectElement([option(true, false), option(false, false)])]).reloaded, true, 'the first shown by the browser');
    assert.equal(firstTick([new HTMLSelectElement([])]).reloaded, true);
    assert.equal(firstTick([new HTMLSelectElement([option(false, false), option(true, true)])]).reloaded, true);
});

test('no reload without the meta', () => {
    assert.deepEqual(firstTick([], null), {reloaded: false, timers: []});
});
