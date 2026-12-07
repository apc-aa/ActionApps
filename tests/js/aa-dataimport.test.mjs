// The import detail page reloads itself while a run goes on from it (meta aa-import-reload), but not
// while a field of the page is changed and not sent - the reload would lose it; it tries again later.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import fs from 'node:fs';

const code = fs.readFileSync(new URL('../../javascript/dataimport.js', import.meta.url), 'utf8');

/** runs the page script over $fields and fires its first timer: whether it reloaded, and the timers left */
const firstTick = (fields, meta = {content: '5'}) => {
    let reloaded = false;
    const timers = [];
    vm.runInNewContext(code, {
        HTMLSelectElement: class {},
        HTMLFormElement: class {},
        Element: class {},
        document: {
            readyState: 'complete', visibilityState: 'visible', addEventListener() {}, getElementById: () => null,
            querySelector: (sel) => ((sel === 'meta[name="aa-import-reload"]') ? meta : null),
            querySelectorAll: (sel) => ((sel === 'input, textarea, select') ? fields : []),
        },
        window: {addEventListener() {}},
        location: {hash: '', reload: () => { reloaded = true; }},
        setTimeout: (f, ms) => timers.push([f, ms]),
    });
    timers.shift()?.[0]();
    return {reloaded, timers};
};

test('reloads a page whose fields are as loaded', () => {
    assert.equal(firstTick([{type: 'text', value: 'a', defaultValue: 'a'}, {type: 'hidden', value: 'x', defaultValue: ''}]).reloaded, true);
});

test('a name being typed waits for the next try', () => {
    const {reloaded, timers} = firstTick([{type: 'text', value: 'Import 2', defaultValue: 'Import'}]);
    assert.equal(reloaded, false);
    assert.deepEqual(timers.map(([, ms]) => ms), [5000]);
});

test('a checkbox switched waits, a search box does not', () => {
    assert.equal(firstTick([{type: 'checkbox', checked: true, defaultChecked: false}]).reloaded, false);
    assert.equal(firstTick([{type: 'search', value: 'praha', defaultValue: ''}]).reloaded, true);
});

test('no reload without the meta', () => {
    assert.deepEqual(firstTick([], null), {reloaded: false, timers: []});
});
