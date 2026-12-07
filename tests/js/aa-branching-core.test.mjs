// The branching editor knows commands only from the catalog; tests/Unit/Stringexpand/CatalogTest.php checks that
// the fixture equals AA\Stringexpand\Catalog::commands() and that the branching commands are the engine's conditions.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    isBranching, shapeOf, readSeq, writeSeq, setParam, setCode, setName, needsWrap, problems,
    addOption, addVariant, addElse, removeAt, restore, setCommand, insertBranching, rereadCode,
} from '../../javascript/widgets/aa-branching-core.js';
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

const seqAt = (seq, path) => (path.length ? bodyAt(seq, path).seq : seq);
const branchingAt = (seq, path) => seqAt(seq, path.slice(0, -1))[path.at(-1)];

// the steps of a write case, by the key that names the step; removed: what removeAt() gave, for a later restore
const steps = {
    param: (seq, path, step) => setParam(bodyAt(seq, path.slice(0, -1)), path.at(-1), step.value),
    code: (seq, path, step) => setCode(seqAt(seq, path.slice(0, -1))[path.at(-1)], step.text),
    name: (seq, path, step) => setName(bodyAt(seq, path), step.value),
    option: (seq, path) => addOption(branchingAt(seq, path.slice(0, -1)), path.at(-1)),
    variant: (seq, path, step) => addVariant(branchingAt(seq, path), step.cmd, catalog),
    else: (seq, path) => addElse(branchingAt(seq, path)),
    remove: (seq, path, step, removed) => removed.push(removeAt(branchingAt(seq, path.slice(0, -1)), path.at(-1))),
    restore: (seq, path, step, removed) => restore(branchingAt(seq, path), removed.pop()),
    command: (seq, path, step) => setCommand(bodyAt(seq, path), step.cmd, catalog),
    insert: (seq, path, step) => insertBranching(seqAt(seq, path.slice(0, -1)), path.at(-1), step.cmd, catalog),
    reread: (seq, path) => rereadCode(seqAt(seq, path.slice(0, -1)), path.at(-1), scan, catalog),
};

function edit(seq, step, removed) {
    const key = Object.keys(steps).find((k) => step[k]);
    if (!key) {
        throw new Error(`unknown step ${JSON.stringify(step)}`);
    }
    steps[key](seq, step[key], step, removed);
}

for (const { name, text, edits, after, tree, problems: expected = [] } of cases.write) {
    test(`writeSeq: ${name}`, () => {
        const seq = readSeq(text, scan, catalog);
        const removed = [];
        edits.forEach((step) => edit(seq, step, removed));
        assert.equal(writeSeq(seq, scan), after);
        assert.deepEqual(problems(seq, scan, catalog), expected);
        if (tree) {
            assert.deepEqual(short(seq), tree);
        }
    });
}

test('addOption: only a command with a group has options', () => {
    const seq = readSeq('{if1:a:A}', scan, catalog);
    assert.throws(() => addOption(seq[1], 0), /option/);
});

test('removeAt and restore give back the same objects', () => {
    const seq = readSeq('{ifeq:{_#A}:a:A:b:B:C}', scan, catalog);
    const [first, second] = seq[1].variants;
    const els = seq[1].els;
    const gone = removeAt(seq[1], 0);
    const noElse = removeAt(seq[1], 'else');
    assert.deepEqual(seq[1].variants, [second]);
    assert.equal(seq[1].els, null);
    restore(seq[1], noElse);
    restore(seq[1], gone);
    assert.deepEqual(seq[1].variants, [first, second]);
    assert.equal(seq[1].els, els);
});

test('setCommand: parameters of the same name stay, the others are dropped', () => {
    const seq = readSeq('{ifset:a:A}\n{ifeq:{_#A}:a:A}', scan, catalog);
    setCommand(seq[1].variants[0], 'iftext', catalog);
    setCommand(seq[3].variants[0], 'ifin', catalog);
    assert.deepEqual(seq[1].variants[0].pars, ['a']);
    assert.deepEqual(seq[3].variants[0].pars, ['', '']);
});

test('rereadCode: a branching typed into a code block becomes a node of the tree', () => {
    const seq = readSeq('a\nb', scan, catalog);
    setCode(seq[0], 'a\n{ifset:x:X}\nb');
    assert.equal(rereadCode(seq, 0, scan, catalog), true);
    assert.deepEqual(short(seq), ['a\n', { if: [{ ifset: ['x'], seq: ['X'] }] }, '\nb']);
});

test('rereadCode: a branching on the line of the one before stays code', () => {
    const seq = readSeq('{ifset:a:A}\nb', scan, catalog);
    setCode(seq[2], '{ifset:x:X}\nb');
    assert.equal(rereadCode(seq, 2, scan, catalog), false);
    assert.equal(seq.length, 3);
});

test('rereadCode: a branching typed inside an expression opened in another block stays code', () => {
    const seq = readSeq('a\n{ifset:y:Y}\nb', scan, catalog);
    setCode(seq[0], 'a{item:1:\n');
    setCode(seq[2], '\n{ifset:x:X}\n}b');
    assert.equal(rereadCode(seq, 2, scan, catalog), false);
    assert.equal(seq.length, 3);
});

test('rereadCode: a branching typed inside text braces opened in another block becomes a node', () => {
    const seq = readSeq('.a {\n{ifset:y:Y}\n}', scan, catalog);
    setCode(seq[2], '\n{ifset:x:X}\n}');
    assert.equal(rereadCode(seq, 2, scan, catalog), true);
    assert.deepEqual(short(seq), ['.a {\n', { if: [{ ifset: ['y'], seq: ['Y'] }] }, '\n', { if: [{ ifset: ['x'], seq: ['X'] }] }, '\n}']);
});

const braces = [
    ['a clean text', 'abc\n{ifset:a:{b}}\n', []],
    ['an extra }', 'a}b', [{ where: 'code', path: [0], line: 1, kind: 'extra', count: 1 }]],
    ['an unclosed command', 'x\n{ifset:a', [{ where: 'code', path: [0], line: 2, kind: 'missing', count: 1 }]],
    ['two extra } after a branching', 'x\n{ifset:a:b}\n}}', [{ where: 'code', path: [2], line: 3, kind: 'extra', count: 2 }]],
    ['braces of the code around a branching pair', '.a {\n{ifset:1:x}\n}', []],
];
for (const [name, text, expected] of braces) {
    test(`problems: ${name}`, () => {
        assert.deepEqual(problems(readSeq(text, scan, catalog), scan, catalog), expected);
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
        ['a{_:x}', true],
        ['text {dequote:x}', true],
        ['a{mlx_view:b:c}', true],
        ['{mlx_view}', true],
        ['{item:1:{_:x}}', false],
        ['{_#ALIAS}', false],
        ['{# a:b}', false],
        ['a}b:c', false],
    ];
    for (const [text, wrap] of table) {
        assert.equal(needsWrap(text, scan), wrap, text);
    }
});
