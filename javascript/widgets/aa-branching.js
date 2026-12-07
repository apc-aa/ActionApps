/**
 * The conditions view of <aa-code branching>: the template as a tree of code blocks and branchings.
 * aa-code.js imports it on the first switch and hands over the text and a function that writes it back - never the
 * textarea, whose events belong to the host.
 */

// Carry our own ?v= over: a static import would lose it.
const sibling = (path) => {
    const self = new URL(import.meta.url);
    const url = new URL(path, self);
    url.search = self.search;
    return url.href;
};

const css = Object.assign(document.createElement('link'), { rel: 'stylesheet', href: sibling('../../css/aa-branching.css') });
document.head.append(css);
// without its CSS the tree would be drawn unstyled first and then jump
const [{ readSeq, writeSeq, setCode, shapeOf }] = await Promise.all([
    import(sibling('./aa-branching-core.js')),
    new Promise((resolve) => {
        css.onload = css.onerror = resolve;
    }),
]);

/** element with a class and properties */
const el = (tag, className, props = {}) => Object.assign(document.createElement(tag), { className, ...props });

/**
 * Blank lines around a code block stay in the text; the editor shows the code between them.
 * @return {string[]} [lead, shown, trail]
 */
function around(text) {
    const start = text.slice(0, text.length - text.trimStart().length);
    const lead = start.slice(0, start.lastIndexOf('\n') + 1);
    const rest = text.slice(lead.length);
    const end = rest.slice(rest.trimEnd().length);
    const cut = end.indexOf('\n');
    const trail = (cut < 0) ? '' : end.slice(cut);
    return [lead, rest.slice(0, rest.length - trail.length), trail];
}

/**
 * Without the catalog no command is known as a branching: the field stays in code and its switch says why
 * (loadCommands() has warned in the console). The focus goes in before the host hides its switch - a focused
 * element going away would be a blur, i.e. a change of a live field.
 * @param {HTMLElement} host  the <aa-code branching>; the view goes after its editor
 * @param {{scan: Function, commands: ?Map<string, Object>, text: string, focus: boolean,
 *          write: (text: string) => void, toCode: () => void}} options
 * @return {?{reread: (text: string) => void, focus: () => void, destroy: () => void}}
 *         reread: the field got another text from outside
 */
export function mount(host, { scan, commands, text, focus, write, toCode }) {
    let labels = {};
    try {
        labels = JSON.parse(host.getAttribute('l10n')) ?? {};
    } catch {}
    const sw = host.querySelector(':scope > .aa-code-switch');
    if (!commands) {
        sw.title = labels.unavailable ?? 'The conditions editor is not available';
        return null;
    }
    sw.title = 'Ctrl+Enter';

    let seq = readSeq(text, scan, commands);

    const toCodeButton = el('button', '', { type: 'button', textContent: labels.code ?? 'Code', title: 'Ctrl+Enter' });
    toCodeButton.setAttribute('aria-keyshortcuts', 'Control+Enter');
    toCodeButton.addEventListener('click', toCode);
    const head = el('div', 'aa-branching-head');
    head.append(el('b', '', { textContent: labels.toggle ?? 'Conditions' }), toCodeButton);
    const tree = el('div', 'aa-branching-tree');
    const status = el('div', 'aa-branching-problems');
    status.setAttribute('role', 'status');
    const resultText = el('pre', '');
    const result = el('details', 'aa-branching-result');
    result.append(el('summary', '', { textContent: labels.result ?? 'Resulting code' }), resultText);
    const showResult = (value = writeSeq(seq, scan)) => {
        if (result.open) {
            resultText.textContent = value;
        }
    };
    result.addEventListener('toggle', () => showResult());

    const root = el('div', 'aa-branching');
    root.append(tree, status, result);
    // the editors in the tree announce their edits on leaving, as any textarea; the field announces its own
    // change through the host - theirs must not reach the form, its live save or its guard
    root.addEventListener('change', (e) => e.stopPropagation());
    // the fields of the tree stand inside the form of the page; Enter there is no submit
    root.addEventListener('keydown', (e) => {
        if ((e.key === 'Enter') && !e.ctrlKey && !e.metaKey && (e.target.localName === 'input')) {
            e.preventDefault();
        }
    });

    const changed = () => {
        const value = writeSeq(seq, scan);
        write(value);
        showResult(value);
    };

    const codeBlock = (node) => {
        const [lead, shown, trail] = around(node.text);
        // defaultValue: form.reset() must not empty it before the tree is read again
        const ta = el('textarea', '', { rows: 1, spellcheck: false, defaultValue: shown });
        ta.setAttribute('aria-label', labels.code ?? 'Code');
        // the code editor reports its edits by a keypress on its textarea; input is the bare textarea before it loads
        const edited = () => {
            setCode(node, lead + ta.value + trail);
            changed();
        };
        ta.addEventListener('keypress', edited);
        ta.addEventListener('input', edited);
        const editor = el('aa-code', 'aa-branching-code');
        editor.setAttribute('syntax', 'html');
        editor.append(ta);
        return editor;
    };

    const param = (value, name) => {
        // an input would drop the line ends
        const lines = value.split('\n').length;
        const field = el((lines > 1) ? 'textarea' : 'input', 'aa-branching-param', {
            defaultValue: value, readOnly: true, spellcheck: false, placeholder: name, title: name,
        });
        if (lines > 1) {
            field.rows = Math.min(lines, 8);
        } else {
            field.size = Math.max(8, Math.min(64, value.length + 1));
        }
        field.setAttribute('aria-label', name);
        return field;
    };

    const keyword = () => el('span', 'aa-branching-kw', { textContent: 'else' });

    const command = (cmd) => el('span', 'aa-branching-cmd', {
        textContent: cmd,
        title: (commands.get(cmd)?.desc ?? '').split(/(?<=\.)\s/)[0],
    });

    const name = (body) => (body.name ? [el('span', 'aa-branching-name', { textContent: body.name })] : []);

    const params = (variant, from, to) => {
        const shape = shapeOf(commands.get(variant.cmd));
        const names = [...shape.head, ...(shape.option ?? [])];
        return variant.pars.slice(from, to).map((value, k) => param(value, names[from + k] ?? ''));
    };

    const body = (b) => {
        const box = el('div', 'aa-branching-body');
        box.append(...blocks(b.seq));
        return box;
    };

    // one command: its head on its line, its options indented under it; a single option stays on that line
    const run = (variants, isElse) => {
        const [first] = variants;
        const line = el('div', 'aa-branching-row');
        if (isElse) {
            line.append(keyword());
        }
        line.append(command(first.cmd), ...params(first, 0, first.head));
        const box = el('div', 'aa-branching-run');
        if (variants.length === 1) {
            line.append(...params(first, first.head), ...name(first));
            box.append(line, body(first));
            return box;
        }
        box.append(line, ...variants.map((v) => {
            const option = el('div', 'aa-branching-option');
            const optionLine = el('div', 'aa-branching-row');
            optionLine.append(...params(v, v.head), ...name(v));
            option.append(optionLine, body(v));
            return option;
        }));
        return box;
    };

    const branching = (b) => {
        const box = el('div', 'aa-branching-if');
        for (let i = 0; i < b.variants.length;) {
            let j = i + 1;
            while ((j < b.variants.length) && !b.variants[j].own) {
                j++;
            }
            box.append(run(b.variants.slice(i, j), i > 0));
            i = j;
        }
        if (b.els) {
            const line = el('div', 'aa-branching-row');
            line.append(keyword(), ...name(b.els));
            const els = el('div', 'aa-branching-run');
            els.append(line, body(b.els));
            box.append(els);
        }
        return box;
    };

    // white space between branchings stays in the text without a box; a seq of nothing else keeps its box to type in
    const blocks = (list) => list
        .filter((node) => (node.k === 'if') || (list.length === 1) || node.text.trim())
        .map((node) => ((node.k === 'if') ? branching(node) : codeBlock(node)));

    // A focused element taken out of the page is a blur of the host, i.e. a change of a live field: the focus
    // moves to the head, which stays, before the blocks go.
    const draw = () => {
        if (root.contains(document.activeElement)) {
            toCodeButton.focus();
        }
        while (head.nextSibling) {
            head.nextSibling.remove();
        }
        tree.append(...blocks(seq));
        showResult();
    };

    tree.append(head);
    draw();
    host.append(root);
    if (focus) {
        toCodeButton.focus();
    }

    return {
        reread(value) {
            seq = readSeq(value, scan, commands);
            draw();
        },
        focus:   () => toCodeButton.focus(),
        destroy: () => root.remove(),
    };
}
