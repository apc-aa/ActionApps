// The mapping form of the import detail: a click on a source column puts its {index:...} where the cursor is
// in the expression, the selection replaced, and the cursor goes after the inserted text.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { insertAt, kindsOf, usableExpr } from '../../javascript/dataimport-mapping.js';

test('insertAt at the start', () => {
    assert.deepEqual(insertAt('{x}', 0, 0, '{index:A}'), { value: '{index:A}{x}', caret: 9 });
});

test('insertAt at the end', () => {
    assert.deepEqual(insertAt('ab', 2, 2, '{index:A}'), { value: 'ab{index:A}', caret: 11 });
});

test('insertAt replaces the selection', () => {
    assert.deepEqual(insertAt('a-old-b', 1, 6, '{index:A}'), { value: 'a{index:A}b', caret: 10 });
});

test('insertAt into an empty field', () => {
    assert.deepEqual(insertAt('', 0, 0, '{index:A}'), { value: '{index:A}', caret: 9 });
});

test('insertAt takes a backward selection and positions out of range as the browser would', () => {
    assert.deepEqual(insertAt('a-old-b', 6, 1, 'X'), { value: 'aXb', caret: 2 });
    assert.deepEqual(insertAt('ab', 5, 9, 'X'), { value: 'abX', caret: 3 });
});

test('kindsOf reads the space-separated list of an input', () => {
    assert.deepEqual(kindsOf('expr multi'), ['expr', 'multi']);
    assert.deepEqual(kindsOf(' column '), ['column']);
    assert.deepEqual(kindsOf(null), []);
});

test('usableExpr: a column goes only into an expression the page still has and shows', () => {
    const expr = (connected, hiddenAncestor) => ({ isConnected: connected, closest: (sel) => (sel === '[hidden]' && hiddenAncestor ? {} : null) });
    const shown = expr(true, false);
    assert.equal(usableExpr(shown), shown);
    assert.equal(usableExpr(expr(true, true)), null, 'its row switched to another kind');
    assert.equal(usableExpr(expr(false, false)), null, 'gone from the page');
    assert.equal(usableExpr(null), null, 'none yet');
});
