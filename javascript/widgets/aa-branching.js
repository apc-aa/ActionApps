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
const [core] = await Promise.all([
    import(sibling('./aa-branching-core.js')),
    new Promise((resolve) => {
        css.onload = css.onerror = resolve;
    }),
]);
const { readSeq, writeSeq, setCode, setParam, setName, shapeOf, isBranching, addOption, addVariant, addElse, removeAt,
    restore, setCommand, insertBranching, rereadCode, problems } = core;

/** element with a class and properties */
const el = (tag, className, props = {}) => Object.assign(document.createElement(tag), { className, ...props });

const button = (className, text, onclick) => {
    const b = el('button', className, { type: 'button', textContent: text });
    b.addEventListener('click', onclick);
    return b;
};

/** "%1" and "%2" of a label; a function as the replacement, so that "$&" in a template stays as it is */
const fill = (label, ...values) => label.replace(/%([12])/g, (m, n) => String(values[n - 1] ?? m));

/** up to the first sentence end or line break; a help cut short with "…" ends with a whole word */
const firstSentence = (text) => {
    const first = (text ?? '').split(/[\r\n]|(?<=\.)\s/)[0].trim();
    const word = first.endsWith('…') ? first.slice(0, -1).search(/\s\S*$/) : -1;
    return (word > 0) ? `${first.slice(0, word)}…` : first;
};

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
 * A code editor takes the place of its textarea once its bundle is loaded. Focused before, the textarea would be
 * hidden under the focus - a blur of the host, i.e. a change of a live field; so the focus waits where it is parked.
 */
function focusCode(target, parked) {
    if ((target.localName !== 'aa-code') || target.hasAttribute('ready')) {
        target.focus();
        return false;
    }
    const watch = new MutationObserver(() => {
        watch.disconnect();
        const active = document.activeElement;
        if (target.isConnected && ((active === parked) || (active === document.body))) {
            target.focus();
        }
    });
    watch.observe(target, { attributes: true, attributeFilter: ['ready'] });
    return true;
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
    const unavailable = () => {
        sw.title = labels.unavailable ?? 'The conditions editor is not available';
        return null;
    };
    if (!commands) {
        return unavailable();
    }
    sw.title = 'Ctrl+Enter';
    const label = (key, english) => labels[key] ?? english;

    let seq = null;
    let original = text;    // what "show the original" shows: the text the tree was read from
    let written = text;     // the last text handed to write()
    let removed = null;     // {branching, record, what} - the last deletion, until another change
    let showOriginal = false;
    const shown = new WeakSet();    // empty code blocks the user asked for
    const off = new AbortController();
    let destroyed = false;

    const toCodeButton = el('button', '', { type: 'button', textContent: label('code', 'Code'), title: 'Ctrl+Enter' });
    toCodeButton.setAttribute('aria-keyshortcuts', 'Control+Enter');
    toCodeButton.addEventListener('click', toCode);
    const head = el('div', 'aa-branching-head');
    head.append(el('b', '', { textContent: label('toggle', 'Conditions') }), toCodeButton);
    const tree = el('div', 'aa-branching-tree');
    const status = el('div', 'aa-branching-problems');
    status.setAttribute('role', 'status');
    const resultText = el('pre', '');
    const which = button('aa-branching-which', '', () => {
        showOriginal = !showOriginal;
        showResult();
    });
    const result = el('details', 'aa-branching-result');
    result.append(el('summary', '', { textContent: label('result', 'Resulting code') }), which, resultText);
    const showResult = (value = writeSeq(seq, scan)) => {
        if (!result.open) {
            return;
        }
        const changed = value !== original;
        which.hidden = !changed;
        which.setAttribute('aria-pressed', String(showOriginal && changed));
        which.textContent = (showOriginal && changed) ? label('showNew', 'show the new') : label('showOriginal', 'show the original');
        resultText.textContent = (showOriginal && changed) ? original : value;
    };
    result.addEventListener('toggle', () => showResult());

    const report = () => {
        const lines = problems(seq, scan, commands).map((p) => {
            if (p.kind === 'resplit') {
                return (p.where === 'param')
                    ? fill(label('resplitParam', 'Line %1: a parameter of this condition would read differently after saving. Check that it does not end with # and holds no command with unquoted output (_, dequote, mlx_view).'), p.line)
                    : fill(label('resplit', 'Line %1: this condition would read differently after saving. Check that it stands on its own lines and is not inside another expression.'), p.line);
            }
            return (p.kind === 'extra')
                ? fill(label('extra', 'Line %1: closing braces without an opening one: %2.'), p.line, p.count)
                : fill(label('missing', 'Line %1: opening braces that are not closed: %2.'), p.line, p.count);
        });
        // a live region: rewritten only when the news differ
        if (lines.join('\n') !== [...status.children].map((p) => p.textContent).join('\n')) {
            status.replaceChildren(...lines.map((line) => el('p', '', { textContent: line })));
        }
    };

    // the result and the report read the whole text: once the typing pauses
    let following = 0;
    const follow = () => {
        clearTimeout(following);
        following = 0;
        showResult();
        report();
    };

    /** after every change of the tree: the text goes to the field at once (a form may go by submit()) */
    const update = () => {
        const value = writeSeq(seq, scan);
        if (value !== written) {
            written = value;
            write(value);
        }
        clearTimeout(following);
        following = setTimeout(follow, 150);
    };

    const root = el('div', 'aa-branching');
    root.append(tree, status, result);
    // the editors in the tree announce their edits on leaving, as any textarea; the field announces its own
    // change through the host - theirs must not reach the form, its live save or its guard
    root.addEventListener('change', (e) => e.stopPropagation());
    root.addEventListener('focusout', (e) => {
        if (following && !root.contains(e.relatedTarget)) {
            follow();
        }
    });
    // the fields of the tree stand inside the form of the page; Enter there is no submit
    root.addEventListener('keydown', (e) => {
        if ((e.key === 'Enter') && !e.ctrlKey && !e.metaKey && (e.target.localName === 'input')) {
            e.preventDefault();
        }
    });

    // Which element stands for which part of the tree: a redraw puts the focus on the new one.
    const marks = new WeakMap();    // part -> {role: element}
    const markOf = new WeakMap();   // element -> [part, role]
    const mark = (part, role, element) => {
        marks.set(part, { ...marks.get(part), [role]: element });
        markOf.set(element, [part, role]);
        return element;
    };
    const marked = (active) => {
        for (let node = active; node && (node !== root); node = node.parentElement) {
            if (markOf.has(node)) {
                return markOf.get(node);
            }
        }
        return null;
    };
    const boxes = new WeakMap();    // seq or branching -> its element
    // the part whose editor gets the focus once it is ready; a redraw meanwhile hands it on to the new editor
    let awaited = null;
    root.addEventListener('focusin', (e) => {
        if (e.target !== toCodeButton) {
            awaited = null;
        }
    });

    /**
     * Draws a part of the tree again. A focused element taken out of the page is a blur of the host, i.e. a change
     * of a live field: the focus moves to the head, which stays, before the old elements go.
     * @param {Array|Object} part a seq or a branching
     * @param {?Array} to [part, role] to focus afterwards; null - where the focus was
     */
    const redraw = (part, to = null) => {
        closeMenu(false);
        const old = boxes.get(part);
        const inside = !!old?.contains(document.activeElement);
        const parked = (document.activeElement === toCodeButton) ? awaited : null;
        const back = to ?? (inside ? marked(document.activeElement) : parked);
        if (inside || (to && root.contains(document.activeElement))) {
            toCodeButton.focus();
        }
        old?.replaceWith(Array.isArray(part) ? seqBox(part, part === seq) : branching(part));
        const target = back && marks.get(back[0])?.[back[1]];
        awaited = (target?.isConnected && focusCode(target, toCodeButton)) ? back : null;
        update();
    };

    /** the undo of the last deletion is offered until the next change */
    const forget = () => {
        marks.get(removed?.branching)?.undo?.remove();
        removed = null;
    };

    // --- menus: one open at a time; Esc closes and returns the focus, a click outside or Tab away closes
    let menu = null;
    const closeMenu = (refocus) => {
        if (!menu) {
            return;
        }
        const { list, opener } = menu;
        menu = null;
        opener.setAttribute('aria-expanded', 'false');
        // the focus first: a focused menu item taken away would be a blur of the host
        if (refocus || list.contains(document.activeElement)) {
            opener.focus();
        }
        list.remove();
        runPending();
    };
    document.addEventListener('pointerdown', (e) => {
        if (menu && !menu.list.contains(e.target) && !menu.opener.contains(e.target)) {
            closeMenu(false);
        }
    }, { capture: true, signal: off.signal });

    /**
     * @param {HTMLElement} opener the button
     * @param {{content: (string|Node)[], act: Function, checked?: boolean}[]} items
     */
    const openMenu = (opener, items, className) => {
        const again = menu?.opener === opener;
        closeMenu(again);
        if (again) {
            return;
        }
        const list = el('div', `aa-branching-menu ${className}`.trim());
        list.setAttribute('role', 'menu');
        for (const { content, act, checked } of items) {
            const item = el('button', '', { type: 'button', tabIndex: -1 });
            item.setAttribute('role', (checked === undefined) ? 'menuitem' : 'menuitemradio');
            if (checked !== undefined) {
                item.setAttribute('aria-checked', String(checked));
                // the current one is marked apart from the focus, which can stand on it too
                const check = el('span', 'aa-branching-check', { textContent: checked ? '✓' : '' });
                check.setAttribute('aria-hidden', 'true');
                item.append(check);
            }
            item.append(...content);
            item.addEventListener('click', () => {
                closeMenu(true);
                act();
            });
            list.append(item);
        }
        const all = [...list.children];
        list.addEventListener('keydown', (e) => {
            const at = all.indexOf(document.activeElement);
            const go = { ArrowDown: at + 1, ArrowUp: at - 1, Home: 0, End: all.length - 1 }[e.key];
            if (go !== undefined) {
                e.preventDefault();
                all[(go + all.length) % all.length].focus();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                closeMenu(true);
            } else if (e.key === 'Tab') {
                closeMenu(true);
            }
        });
        opener.after(list);
        opener.setAttribute('aria-expanded', 'true');
        menu = { list, opener };
        // on a narrow screen it would run off the right edge
        const box = list.getBoundingClientRect();
        const over = box.right - document.documentElement.clientWidth + 8;
        if (over > 0) {
            list.style.left = `${-Math.max(0, Math.min(over, box.left - 8))}px`;
        }
        (all.find((item) => item.getAttribute('aria-checked') === 'true') ?? all[0])?.focus();
    };

    const menuButton = (className, content, ariaLabel, items, menuClass = '') => {
        const holder = el('span', 'aa-branching-menuhost');
        const b = el('button', className, { type: 'button' });
        b.append(...content);
        if (ariaLabel) {
            b.setAttribute('aria-label', ariaLabel);
        }
        b.setAttribute('aria-haspopup', 'menu');
        b.setAttribute('aria-expanded', 'false');
        b.addEventListener('click', () => openMenu(b, items(), menuClass));
        holder.append(b);
        return [holder, b];
    };

    /** the branching commands of the catalog, each with the first sentence of its help */
    const pickCommand = (current, pick) => [...commands]
        .filter(([, cmd]) => isBranching(cmd) && !cmd.deprecated)
        .map(([name, cmd]) => ({
            content: [el('code', '', { textContent: name }), el('small', '', { textContent: firstSentence(cmd.desc) })],
            act:     () => pick(name),
            checked: (current === null) ? undefined : (name === current),
        }));

    // --- code blocks

    // A typed branching is read when the block is left, not while typing - after the focus settles, and after the
    // click that moved it: drawn again under the pointer, the clicked button would get no click. An open menu
    // would be drawn away too: the reading waits until it closes.
    let pressing = false;
    let pending = [];
    const runPending = () => setTimeout(() => {
        if (!pressing && !menu) {
            const run = pending;
            pending = [];
            run.forEach((fn) => fn());
        }
    });
    const later = (fn) => {
        pending.push(fn);
        runPending();
    };
    root.addEventListener('pointerdown', () => {
        pressing = true;
    });
    // pointercancel: a touch that became a scroll
    for (const type of ['pointerup', 'pointercancel']) {
        document.addEventListener(type, () => {
            if (pressing) {
                pressing = false;
                runPending();
            }
        }, { capture: true, signal: off.signal });
    }

    const codeBlock = (node, list) => {
        const initial = node.text;
        const [lead, shownText, trail] = around(initial);
        // defaultValue: form.reset() must not empty it before the tree is read again
        const ta = el('textarea', '', { rows: 1, spellcheck: false, defaultValue: shownText });
        ta.setAttribute('aria-label', label('code', 'Code'));
        ta.placeholder = label('code', 'Code');
        // the code editor reports its edits by a keypress on its textarea; input is the bare textarea before it loads
        const edited = () => {
            if (ta.value === shownText) {
                setCode(node, initial);
            } else {
                // a branching next to the code must keep its own lines
                const at = list.indexOf(node);
                let value = lead + ta.value + trail;
                if (ta.value.trim()) {
                    if ((at > 0) && !value.slice(0, value.length - value.trimStart().length).includes('\n')) {
                        value = `\n${value}`;
                    }
                    if ((at < list.length - 1) && !value.slice(value.trimEnd().length).includes('\n')) {
                        value += '\n';
                    }
                }
                setCode(node, value);
            }
            editor.classList.toggle('aa-branching-empty', !ta.value);
            update();
        };
        ta.addEventListener('keypress', edited);
        ta.addEventListener('input', edited);
        const editor = mark(node, 'code', el('aa-code', shownText ? 'aa-branching-code' : 'aa-branching-code aa-branching-empty'));
        editor.setAttribute('syntax', 'html');
        // the bundle has no placeholder of its own; the CSS shows this one over an empty editor
        editor.setAttribute('placeholder', ta.placeholder);
        editor.append(ta);
        editor.addEventListener('focusout', (e) => {
            if (editor.contains(e.relatedTarget)) {
                return;
            }
            later(() => {
                // a menu action may have drawn the block anew meanwhile
                const now = marks.get(node)?.code;
                const at = list.indexOf(node);
                if (!destroyed && now?.isConnected && (at >= 0) && !now.contains(document.activeElement)
                    && rereadCode(list, at, scan, commands)) {
                    redraw(list);
                }
            });
        });
        if (shownText || (list.indexOf(node) === list.length - 1)) {
            return editor;
        }
        // an empty block between two others is where a new branching goes
        const gap = el('div', 'aa-branching-gap');
        const [addIf, opener] = menuButton('aa-branching-link', [label('addIf', '+ if')], '', () => pickCommand(null, (cmd) => {
            forget();
            const b = insertBranching(list, list.indexOf(node), cmd, commands);
            redraw(list, firstField(b.variants[0]));
        }), 'aa-branching-cmds');
        mark(node, 'addIf', opener);
        gap.append(editor, addIf);
        return gap;
    };

    /** an empty code block at the start or the end of a seq is hidden; between two branchings it is the place to type */
    const visible = (node, list) => (list.length === 1) || !!node.text.trim() || shown.has(node)
        || ((list[0] !== node) && (list.at(-1) !== node));

    const blocks = (list) => list.filter((node) => (node.k === 'if') || visible(node, list))
        .map((node) => ((node.k === 'if') ? branching(node) : codeBlock(node, list)));

    /** a seq; the whole template ends with "+ if" - in a branch, that is in the menu of the variant */
    const seqBox = (list, top = false) => {
        const box = el('div', top ? 'aa-branching-seq' : 'aa-branching-body');
        boxes.set(list, box);
        box.append(...blocks(list));
        if (!top) {
            return box;
        }
        const end = el('div', 'aa-branching-actions');
        const [addIf, opener] = menuButton('aa-branching-link', [label('addIf', '+ if')], '', () => pickCommand(null, (cmd) => {
            forget();
            const b = insertBranching(list, list.length - 1, cmd, commands);
            redraw(list, firstField(b.variants[0]));
        }), 'aa-branching-cmds');
        mark(list, 'addIf', opener);
        end.append(addIf);
        const tail = list.at(-1);
        if (!visible(tail, list)) {
            end.append(mark(list, 'codeAtEnd', button('aa-branching-link', label('codeAtEnd', 'Add code at the end'), () => {
                shown.add(tail);
                redraw(list, [tail, 'code']);
            })));
        }
        box.append(end);
        return box;
    };

    // --- branchings

    const firstField = (variant) => [variant, variant.pars.length ? 'p0' : 'cmd'];

    const param = (b, variants, index, name) => {
        const value = variants[0].pars[index];
        // an input would drop the line ends
        const lines = value.split('\n').length;
        const field = el((lines > 1) ? 'textarea' : 'input', 'aa-branching-param', {
            defaultValue: value, spellcheck: false, placeholder: name, title: name,
        });
        const fit = () => {
            field.size = Math.max(8, Math.min(64, field.value.length + 1));
        };
        if (lines > 1) {
            field.rows = Math.min(lines, 8);
        } else {
            fit();
        }
        field.setAttribute('aria-label', name);
        field.addEventListener('input', () => {
            // a head parameter belongs to every option of its command - a deleted one would come back with the old
            if ((index < variants[0].head) && (removed?.branching === b)) {
                forget();
            }
            variants.forEach((v) => setParam(v, index, field.value));
            if (lines === 1) {
                fit();
            }
            update();
        });
        return mark(variants[0], `p${index}`, field);
    };

    const nameField = (body) => {
        const field = el('input', 'aa-branching-name', {
            defaultValue: body.name, spellcheck: false, placeholder: label('name', 'name'),
        });
        const fit = () => {
            field.size = Math.max(6, Math.min(48, field.value.length + 1));
        };
        fit();
        field.setAttribute('aria-label', label('name', 'name'));
        field.addEventListener('input', () => {
            // what setName() drops goes from the field too; the spaces stay while typing
            const drop = /[{}\n]/g;
            const kept = field.value.replace(drop, '');
            if (kept !== field.value) {
                const caret = field.value.slice(0, field.selectionStart).replace(drop, '').length;
                field.value = kept;
                field.setSelectionRange(caret, caret);
            }
            setName(body, field.value);
            fit();
            update();
        });
        return mark(body, 'name', field);
    };

    const keyword = () => el('span', 'aa-branching-kw', { textContent: 'else' });

    /** the command of a run of options: changing it changes them all */
    const commandPicker = (b, run) => {
        const [first] = run;
        const [holder, opener] = menuButton('aa-branching-cmd', [first.cmd, el('span', 'aa-branching-caret', { textContent: '▾' })], '',
            () => pickCommand(first.cmd, (cmd) => {
                forget();
                run.forEach((v) => setCommand(v, cmd, commands));
                redraw(b, [first, 'cmd']);
            }), 'aa-branching-cmds');
        opener.title = firstSentence(commands.get(first.cmd)?.desc);
        opener.querySelector('.aa-branching-caret').setAttribute('aria-hidden', 'true');
        mark(first, 'cmd', opener);
        return holder;
    };

    const params = (b, variants, from, to) => {
        const [v] = variants;
        const shape = shapeOf(commands.get(v.cmd));
        const names = [...shape.head, ...(shape.option ?? [])];
        const out = [];
        for (let k = from; k < to; k++) {
            out.push(param(b, variants, k, names[k] ?? ''));
        }
        return out;
    };

    const what = (b, body) => body.name || ((body === b.els) ? 'else' : [body.cmd, ...body.pars].filter((p) => p.trim()).join(' '));

    /** the menu of a variant or of the else */
    const actions = (b, body) => {
        const [holder, opener] = menuButton('aa-branching-more', ['⋯'], label('actions', 'Actions'), () => {
            const items = [];
            const isElse = body === b.els;
            if (!isElse && (body.pars.length > body.head)) {
                items.push({
                    content: [label('optionBelow', 'Add option below')],
                    act:     () => {
                        forget();
                        const option = addOption(b, b.variants.indexOf(body));
                        redraw(b, [option, `p${option.head}`]);
                    },
                });
            }
            const tail = body.seq.at(-1);
            if (!visible(tail, body.seq)) {
                items.push({
                    content: [label('codeAtEnd', 'Add code at the end')],
                    act:     () => {
                        shown.add(tail);
                        redraw(b, [tail, 'code']);
                    },
                });
            }
            // a new branching goes after the code of the branch
            items.push({
                content: [label('addIf', '+ if')],
                act:     () => openMenu(opener, pickCommand(null, (cmd) => {
                    forget();
                    const added = insertBranching(body.seq, body.seq.length - 1, cmd, commands);
                    redraw(b, firstField(added.variants[0]));
                }), 'aa-branching-cmds'),
            });
            items.push({
                content: [label('delete', 'Delete')],
                act:     () => {
                    forget();
                    const record = removeAt(b, isElse ? 'else' : b.variants.indexOf(body));
                    removed = { branching: b, record, what: what(b, body) };
                    redraw(b, [b, 'undoButton']);
                },
            });
            return items;
        });
        mark(body, 'menu', opener);
        return holder;
    };

    const body = (b) => seqBox(b.seq);

    // one command: its head on its line, its options indented under it; a single option stays on that line
    const run = (b, variants, isElse) => {
        const [first] = variants;
        const line = el('div', 'aa-branching-row');
        if (isElse) {
            line.append(keyword());
        }
        line.append(commandPicker(b, variants), ...params(b, variants, 0, first.head));
        const box = el('div', 'aa-branching-run');
        if (variants.length === 1) {
            line.append(...params(b, variants, first.head, first.pars.length), nameField(first), actions(b, first));
            box.append(line, body(first));
            return box;
        }
        box.append(line, ...variants.map((v) => {
            const option = el('div', 'aa-branching-option');
            const optionLine = el('div', 'aa-branching-row');
            optionLine.append(...params(b, [v], v.head, v.pars.length), nameField(v), actions(b, v));
            option.append(optionLine, body(v));
            return option;
        }));
        return box;
    };

    const undoRow = (b) => {
        const row = el('div', 'aa-branching-undo');
        const undo = button('aa-branching-link', label('undo', 'Undo'), () => {
            const { record } = removed;
            removed = null;
            restore(b, record);
            redraw(b, [record.body, 'menu']);
        });
        row.append(el('span', '', { textContent: `${fill(label('deleted', '%1 deleted.'), removed.what)} ` }), undo);
        mark(b, 'undoButton', undo);
        return mark(b, 'undo', row);
    };

    const branching = (b) => {
        const box = el('div', 'aa-branching-if');
        boxes.set(b, box);
        for (let i = 0; i < b.variants.length;) {
            let j = i + 1;
            while ((j < b.variants.length) && !b.variants[j].own) {
                j++;
            }
            box.append(run(b, b.variants.slice(i, j), i > 0));
            i = j;
        }
        const undone = (removed?.branching === b) ? removed.record.index : null;
        if ((undone !== null) && (undone !== 'else')) {
            box.append(undoRow(b));
        }
        // the new variants come where these stand: after the others, before the else
        const row = el('div', 'aa-branching-actions');
        const last = b.variants.at(-1);
        if (last && (last.pars.length > last.head)) {
            row.append(mark(b, 'addOption', button('aa-branching-link', label('addOption', '+ option'), () => {
                forget();
                const option = addOption(b, b.variants.length - 1);
                redraw(b, [option, `p${option.head}`]);
            })));
        }
        const [addIf, opener] = menuButton('aa-branching-link',
            [last ? label('addElseIf', '+ else if') : label('addIf', '+ if')], '', () => pickCommand(null, (cmd) => {
                forget();
                redraw(b, firstField(addVariant(b, cmd, commands)));
            }), 'aa-branching-cmds');
        mark(b, 'addIf', opener);
        row.append(addIf);
        if (!b.els) {
            row.append(mark(b, 'addElse', button('aa-branching-link', label('addElse', '+ else'), () => {
                forget();
                const els = addElse(b);
                redraw(b, [els.seq[0], 'code']);
            })));
        }
        box.append(row);
        if (b.els) {
            const line = el('div', 'aa-branching-row');
            line.append(keyword(), nameField(b.els), actions(b, b.els));
            const els = el('div', 'aa-branching-run');
            els.append(line, body(b.els));
            box.append(els);
        }
        if (undone === 'else') {
            box.append(undoRow(b));
        }
        return box;
    };

    const draw = () => {
        if (root.contains(document.activeElement)) {
            toCodeButton.focus();
        }
        closeMenu(false);
        while (head.nextSibling) {
            head.nextSibling.remove();
        }
        tree.append(seqBox(seq, true));
        follow();
    };

    tree.append(head);
    try {
        seq = readSeq(text, scan, commands);
        draw();
    } catch (e) {
        // the field stays in code
        console.error(e);
        off.abort();
        return unavailable();
    }
    host.append(root);
    if (focus) {
        toCodeButton.focus();
    }

    return {
        reread(value) {
            seq = readSeq(value, scan, commands);
            original = written = value;
            removed = null;
            draw();
        },
        focus:   () => toCodeButton.focus(),
        destroy: () => {
            destroyed = true;
            clearTimeout(following);
            off.abort();
            root.remove();
        },
    };
}
