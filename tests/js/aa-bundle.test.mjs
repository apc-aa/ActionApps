// The code editor bundle and the modules beside it. dev/ is not in dist, so a module under
// javascript/ that reaches outside it would break on every install.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join, relative, resolve, dirname, isAbsolute } from 'node:path';

const root = fileURLToPath(new URL('../../javascript/', import.meta.url));

test('the bundle exports createEditor, scan and loadCommands', () => {
    // the bundle touches the DOM when imported, so its export list is read as text
    const text = readFileSync(join(root, 'codemirror6.min.js'), 'utf8');
    const list = text.match(/export\s*\{([^}]*)\}\s*;?\s*$/);
    assert.ok(list, 'no export list at the end of the bundle');
    const names = list[1].split(',').map(e => e.trim().split(/\s+as\s+/).pop());
    for (const name of ['createEditor', 'scan', 'loadCommands']) {
        assert.ok(names.includes(name), `${name} is not exported`);
    }
});

function sources(dir) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
        const path = join(dir, e.name);
        if (e.isDirectory()) {
            return sources(path);
        }
        return (e.name.endsWith('.js') && !e.name.endsWith('.min.js')) ? [path] : [];
    });
}

// every relative path a module loads: import ... from, export ... from, import() - modules, which must stay in
// javascript/ - and new URL(..., import.meta.url), a file of the server
const SPECIFIER = new RegExp([
    /\b(?:import|export)\s*(?:[\w*{}\s,$]+\s*from\s*)?['"]([^'"]+)['"]/.source,
    /\bimport\s*\(\s*['"]([^'"]+)['"]\s*\)/.source,
    /\bnew\s+URL\s*\(\s*['"]([^'"]+)['"]\s*,\s*import\.meta\.url\s*\)/.source,
].join('|'), 'g');

const specifiers = (text) => [...text.matchAll(SPECIFIER)].map((m) => ({
    spec: (m[1] ?? m[2] ?? m[3]).split(/[?#]/)[0],
    url: m[3] !== undefined,
}));

// the directories dev/release/dist-exclude.txt leaves out of dist
const NOT_IN_DIST = ['dev', 'doc', 'tests'];

test('the import guard sees every form of a path', () => {
    const text = [
        "import { a } from './a.js';",
        "import './b.js';",
        "const c = await import('./c.js');",
        "export { d } from './d.js';",
        "export * from './e.js';",
        "export * as f from './f.js';",
        "const g = new URL('./g.json', import.meta.url);",
    ].join('\n');
    assert.deepEqual(specifiers(text).map(({ spec, url }) => (url ? 'url ' : '') + spec),
        ['./a.js', './b.js', './c.js', './d.js', './e.js', './f.js', 'url ./g.json']);
});

test('no module under javascript/ loads a module from outside javascript/ or a file dist has not', () => {
    const outside = [];
    for (const file of sources(root)) {
        for (const { spec, url } of specifiers(readFileSync(file, 'utf8'))) {
            if (!spec.startsWith('.')) {
                continue;
            }
            const target = resolve(dirname(file), spec);
            const rel = relative(url ? join(root, '..') : root, target);
            if (rel.startsWith('..') || isAbsolute(rel) || (url && NOT_IN_DIST.includes(rel.split(/[\\/]/)[0]))) {
                outside.push(`${relative(root, file)}: ${spec}`);
            }
        }
    }
    assert.deepEqual(outside, []);
});
