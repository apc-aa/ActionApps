// The branching editor knows commands only from the catalog; tests/Unit/Stringexpand/CatalogTest.php checks that
// the fixture equals AA\Stringexpand\Catalog::commands() and that the branching commands are the engine's conditions.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { isBranching, shapeOf } from '../../javascript/widgets/aa-branching-core.js';

const { commands } = JSON.parse(readFileSync(new URL('./aa-branching-catalog.json', import.meta.url), 'utf8'));

test('isBranching: the ten if commands and nothing else of the fixture', () => {
    const branching = Object.keys(commands).filter((name) => isBranching(commands[name]));
    assert.deepEqual(branching.sort(), ['if', 'if1', 'ifbit', 'ifeq', 'ifeqfield', 'ifin', 'ifintersect', 'ifset', 'iftext', 'iftype']);
});

test('isBranching: a repeated group or a default is not enough', () => {
    assert.equal(isBranching(commands.and), false);
    assert.equal(isBranching(commands.switch), false);
    assert.equal(isBranching(commands.item), false);
});

test('shapeOf', () => {
    const shapes = [
        ['ifset', { head: [], option: ['condition'] }],
        ['iftext', { head: [], option: ['condition'] }],
        ['ifeq', { head: ['etalon'], option: ['option'] }],
        ['ifin', { head: ['haystack'], option: ['needle'] }],
        ['if', { head: ['value', 'operator'], option: ['compare'] }],
        ['if1', { head: ['condition'], option: null }],
        ['ifeqfield', { head: ['item_id', 'field', 'var'], option: null }],
    ];
    for (const [name, shape] of shapes) {
        assert.deepEqual(shapeOf(commands[name]), shape, name);
    }
});

test('shapeOf leaves the catalog entry as it was', () => {
    const entry = structuredClone(commands.ifeq);
    shapeOf(entry).head.push('x');
    shapeOf(entry).option.push('x');
    assert.deepEqual(entry, commands.ifeq);
});
