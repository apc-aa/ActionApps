// The branching editor knows commands only from the catalog; tests/Unit/Stringexpand/CatalogTest.php checks that
// the fixture equals AA\Stringexpand\Catalog::commands() and that the branching commands are the engine's conditions.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { isBranching, shapeOf, readSeq, writeSeq, setParam, setCode, setName, needsWrap, problems } from '../../javascript/widgets/aa-branching-core.js';
import { scan } from '../../dev/codemirror6/aa-syntax.js';

const { commands } = JSON.parse(readFileSync(new URL('./aa-branching-catalog.json', import.meta.url), 'utf8'));
const cases = JSON.parse(readFileSync(new URL('./aa-branching-cases.json', import.meta.url), 'utf8'));
const catalog = new Map(Object.entries(commands));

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

// the tree in the short form of aa-branching-cases.json - only what the editor shows
const named = (body, node) => (body.name ? { ...node, name: body.name } : node);
const short = (seq) => seq.map((node) => ((node.k === 'code') ? node.text : {
    if: [
        ...node.variants.map((v) => named(v, { [v.own ? v.cmd : '+' + v.cmd]: v.pars, seq: short(v.seq) })),
        ...(node.els ? [named(node.els, { else: short(node.els.seq) })] : []),
    ],
}));

for (const { name, text, tree } of cases.read) {
    test(`readSeq: ${name}`, () => {
        assert.deepEqual(short(readSeq(text, scan, catalog)), tree);
    });
}

// the lexer is left out on purpose: untouched text must not need it
for (const { name, text } of cases.read) {
    test(`writeSeq: an untouched text comes back the same: ${name}`, () => {
        assert.equal(writeSeq(readSeq(text, scan, catalog)), text);
    });
}

// a path goes down the tree: seq index, variant index or 'else', seq index...
function bodyAt(seq, path) {
    let body = null;
    for (let i = 0; i < path.length; i += 2) {
        const node = (body ? body.seq : seq)[path[i]];
        body = (path[i + 1] === 'else') ? node.els : node.variants[path[i + 1]];
    }
    return body;
}

function edit(seq, step) {
    if (step.param) {
        setParam(bodyAt(seq, step.param.slice(0, -1)), step.param.at(-1), step.value);
    } else if (step.code) {
        const body = bodyAt(seq, step.code.slice(0, -1));
        setCode((body ? body.seq : seq)[step.code.at(-1)], step.text);
    } else {
        setName(bodyAt(seq, step.name), step.value);
    }
}

for (const { name, text, edits, after, problems: expected = [] } of cases.write) {
    test(`writeSeq: ${name}`, () => {
        const seq = readSeq(text, scan, catalog);
        edits.forEach((step) => edit(seq, step));
        assert.equal(writeSeq(seq, scan), after);
        assert.deepEqual(problems(seq, scan, catalog), expected);
    });
}

test('writeSeq: a changed tree needs the lexer', () => {
    const seq = readSeq('{ifset:a:b}', scan, catalog);
    setCode(seq[1].variants[0].seq[0], 'c');
    assert.throws(() => writeSeq(seq), /lexer/);
});

test('needsWrap', () => {
    const table = [
        ['', false],
        ['plain text', false],
        ['a:b', true],
        ['a#:b', true],
        ['see http://x.cz', false],
        ['{view.php?vid=1:x}', false],
        ['a#', true],
        ['a# ', false],
        ['{_:x}', true],
        ['text {dequote:x}', true],
        ['{item:1:{_:x}}', false],
        ['{_#ALIAS}', false],
        ['{# a:b}', false],
        ['a}b:c', false],
    ];
    for (const [text, wrap] of table) {
        assert.equal(needsWrap(text, scan), wrap, text);
    }
});
