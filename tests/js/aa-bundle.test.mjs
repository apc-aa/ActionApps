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

test('no module under javascript/ imports from outside javascript/', () => {
    const specifier = /\bimport\s*(?:[\w*{}\s,$]+\s*from\s*)?['"]([^'"]+)['"]|\bimport\s*\(\s*['"]([^'"]+)['"]\s*\)/g;
    const outside = [];
    for (const file of sources(root)) {
        for (const m of readFileSync(file, 'utf8').matchAll(specifier)) {
            const spec = (m[1] ?? m[2]).split(/[?#]/)[0];
            if (!spec.startsWith('.')) {
                continue;
            }
            const rel = relative(root, resolve(dirname(file), spec));
            if (rel.startsWith('..') || isAbsolute(rel)) {
                outside.push(`${relative(root, file)}: ${spec}`);
            }
        }
    }
    assert.deepEqual(outside, []);
});
