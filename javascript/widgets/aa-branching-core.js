/**
 * Reads {if...} commands of a template as branches, for the branching view of <aa-code>.
 * No DOM here, so that tests/js can load it.
 *
 * Which commands branch, and how, says only the command catalog (AA\Stringexpand\Catalog, GET api/v1/expressions):
 * an entry is {params: [...], repeat?: [...], tail?: [...]} - the repeat group follows params, tail follows it.
 */

// The two parameter names every branching command shares; CatalogTest checks that the commands with else_text
// are exactly the conditions the engine expands lazily.
const ELSE = 'else_text';
const TEXT = 'text';

/**
 * @param {{params: string[], tail?: string[]}} cmd entry of the catalog
 * @returns {boolean} the command prints one of its branches
 */
export function isBranching(cmd) {
    return [...(cmd?.params ?? []), ...(cmd?.tail ?? [])].includes(ELSE);
}

/**
 * @param {{params: string[], repeat?: string[]}} cmd entry of a branching command
 * @returns {{head: string[], option: ?string[]}} head - the leading parameters; option - parameters of one option
 *          without its text, null when the command has a single option ({if1:cond:text:else})
 */
export function shapeOf(cmd) {
    const params = cmd.params ?? [];
    if (cmd.repeat) {
        return { head: [...params], option: cmd.repeat.filter((name) => name !== TEXT) };
    }
    const text = params.indexOf(TEXT);
    return { head: params.slice(0, (text < 0) ? params.length : text), option: null };
}

/**
 * The tree of a template. Code and branchings take turns: a Seq starts and ends with Code, which may be empty, so
 * there is always a block to type into before, between and after the branchings.
 * A branching, a variant and a body also carry `src` - the texts they were read from and the values as read, so that
 * what nobody changed is written back as it was. It is internal to this module; change the tree only by the functions
 * of this module (setParam(), addOption(), removeAt()...). A variant or an else added in the editor has no text it was
 * read from; it is written once it has a parameter or code of its own.
 * @typedef {(Code|Branching)[]} Seq
 * @typedef {{k: 'code', text: string}} Code
 * @typedef {{k: 'if', variants: Variant[], els: ?Body}} Branching
 * @typedef {Body & {cmd: string, pars: string[], own: boolean}} Variant cmd - the catalog name; pars - head and option
 *          parameters as the editor shows them; own - the variant starts a command, it is no further option of the one
 *          before it
 * @typedef {{name: string, seq: Seq}} Body name - the {# name} at the start of the branch, '' for none
 */

const LINE_SPACE = /^[ \t]*$/;
const WRAP = '{-';
const PREFIX = '{x:';   // a bare text in an expression: its own separators are those the lexer finds in it

/**
 * Code and branchings of a template.
 * @param {string} text
 * @param {function(string): {from: number, to: number, kind: string, name: ?{from: number, to: number}, seps: number[]}[]} scan
 *        the lexer of dev/codemirror6/aa-syntax.js
 * @param {Map<string, object>} commands the catalog
 * @returns {Seq}
 */
export function readSeq(text, scan, commands) {
    const spans = scan(text);
    const byFrom = new Map(spans.map((span) => [span.from, span]));
    const seq = [];
    const around = [];   // the spans enclosing the current one, each with: is it outside every expression and comment
    let at = 0;
    for (const span of spans) {
        while (around.length && (around.at(-1).span.to <= span.from)) {
            around.pop();
        }
        // text braces of CSS and JavaScript are no expression - the engine runs a branching inside them
        const free = !around.length || ((around.at(-1).span.kind === 'literal') && around.at(-1).free);
        around.push({ span, free });
        if (!free || !aloneOnLines(text, span)) {
            continue;
        }
        const branching = branchingOf(text, span, byFrom, scan, commands);
        if (branching) {
            seq.push(code(text.slice(at, span.from)), branching);
            at = span.to;
        }
    }
    seq.push(code(text.slice(at)));
    return seq;
}

const code = (text) => ({ k: 'code', text });

function aloneOnLines(text, span) {
    const end = text.indexOf('\n', span.to);
    return LINE_SPACE.test(text.slice(text.lastIndexOf('\n', span.from) + 1, span.from))
        && LINE_SPACE.test(text.slice(span.to, (end < 0) ? text.length : end));
}

// The engine leaves the output of these unquoted, so colons in it would split the parameters (the same test as
// expandCondition() in include/stringexpand.php).
const UNQUOTED = /^\{(?:_:|dequote:|mlx_view)/;

/** a {_:...}, {dequote:...} or {mlx_view...} outside braces of the text, as bare() read it */
function unquotedIn(read, text) {
    let end = 0;
    for (const span of read?.spans ?? []) {
        if (span.from >= end) {   // outside braces
            end = span.to;
            if (UNQUOTED.test(text.slice(span.from, span.to))) {
                return true;
            }
        }
    }
    return false;
}

/**
 * The branching command of the span with its parameters, null when it is none, its count does not fit or a parameter
 * prints unquoted output - the engine would split it by the colons of that output.
 */
function commandOf(text, span, scan, commands) {
    if ((span?.kind !== 'expr') || !span.name) {
        return null;
    }
    const written = text.slice(span.name.from, span.name.to);
    const cmd = commands.get(written.toLowerCase());   // the engine takes command names in any case
    if (!isBranching(cmd)) {
        return null;
    }
    const shape = shapeOf(cmd);
    const params = span.seps.map((sep, i) => text.slice(sep + 1, span.seps[i + 1] ?? (span.to - 1)));
    const head = shape.head.length;
    const group = (shape.option?.length ?? 0) + 1;
    const fits = shape.option
        ? ((params.length >= head + group) && (((params.length - head) % group) <= 1))
        : ((params.length === head + 1) || (params.length === head + 2));
    // a command without a group has a single option: its text, then the else
    const options = shape.option ? Math.floor((params.length - head) / group) : 1;
    if (!fits || params.some((par) => par.includes('{') && unquotedIn(bare(par, scan), par))) {
        return null;
    }
    return { cmd: written.toLowerCase(), written, head, group, options, params };
}

function branchingOf(text, span, byFrom, scan, commands) {
    let command = commandOf(text, span, scan, commands);
    if (!command) {
        return null;
    }
    const branching = { k: 'if', variants: [], els: null, src: text.slice(span.from, span.to) };
    let around = ['', ''];
    for (;;) {
        const { cmd, written, head, group, options, params } = command;
        const last = head + options * group;
        let i = head;
        for (; i < last; i += group) {
            const own = (i === head);
            const raw = [...params.slice(0, head), ...params.slice(i, i + group - 1)];
            const body = bodyOf(params[i + group - 1], scan, commands);
            const pars = raw.map((par) => unquote(par, scan).trim());
            branching.variants.push({
                cmd,
                pars,
                own,
                name: body.name,
                seq: body.seq,
                src: { ...body.src, pars: raw, shown: [...pars], head, ...(own ? { cmd: written, around } : {}) },
            });
        }
        if (i >= params.length) {
            break;
        }
        // an else branch that is one more branching command is the next variant of the same level
        const els = params[i];
        const lead = els.length - els.trimStart().length;
        const inner = els.trim();
        const from = span.to - 1 - els.length + lead;
        const next = byFrom.get(from);
        command = (next?.to === from + inner.length) ? commandOf(text, next, scan, commands) : null;
        if (!command) {
            branching.els = bodyOf(els, scan, commands);
            break;
        }
        around = [els.slice(0, lead), els.slice(lead + inner.length)];
        span = next;
    }
    return branching;
}

/** a branch as the editor shows it: without {-...} around and without #:, its leading {# comment} as the name */
function bodyOf(raw, scan, commands) {
    const lead = raw.length - raw.trimStart().length;
    const end = raw.trimEnd().length;
    const whole = (lead < end) && scan(raw).find((span) => span.from === lead);
    const wrapped = (whole?.to === end) && (raw[lead + 1] === WRAP[1]);
    let shown = wrapped ? raw.slice(lead + 2, end - 1) : unquote(raw, scan);
    let name = '';
    const space = shown.length - shown.trimStart().length;
    const first = scan(shown).find((span) => span.from === space);
    if (first?.kind === 'comment') {
        const comment = shown.slice(first.from + 2, first.to - 1);
        if (!/[{}\n]/.test(comment) && comment.trim()) {
            name = comment.trim();
            shown = shown.slice(0, first.from) + shown.slice(first.to);
        }
    }
    // wrap: the white space outside {-...}, which the engine prints; nameAt: where the name stood in the code
    const src = { text: raw, name, code: shown, wrap: wrapped ? [raw.slice(0, lead), raw.slice(end)] : null, nameAt: name ? space : 0 };
    return { name, seq: readSeq(shown, scan, commands), src };
}

/**
 * Spans and separators of a bare text (a parameter, a branch) as the lexer reads it inside an expression, positions
 * in the text; null when its braces do not pair.
 */
function bare(text, scan) {
    const [outer, ...inner] = scan(PREFIX + text + '}');
    if ((outer?.from !== 0) || (outer.to !== text.length + PREFIX.length + 1)) {
        return null;
    }
    const shift = PREFIX.length;
    return {
        seps: outer.seps.slice(1).map((sep) => sep - shift),
        spans: inner.map((span) => ({ ...span, from: span.from - shift, to: span.to - shift })),
    };
}

/**
 * The text with #: outside braces shown as ":". Which colons split, the lexer says - a colon outside braces that
 * does not split is either quoted by "#" or the one of "http://".
 */
function unquote(text, scan) {
    if (!text.includes('#:')) {
        return text;
    }
    const read = bare(text, scan);
    if (!read) {
        return text;   // unpaired braces - show it as it is
    }
    let out = '';
    let at = 0;
    for (let i = text.indexOf('#:'); i >= 0; i = text.indexOf('#:', i + 2)) {
        const colon = i + 1;
        if (!read.seps.includes(colon) && !read.spans.some((span) => (span.from < colon) && (colon < span.to))) {
            out += text.slice(at, i);
            at = i + 1;
        }
    }
    return out + text.slice(at);
}

/** the text with "#" before each colon that would split it */
function quote(text, scan) {
    const read = bare(text, scan);
    let out = text;
    for (const sep of (read?.seps ?? []).toReversed()) {
        out = out.slice(0, sep) + '#' + out.slice(sep);
    }
    return out;
}

/**
 * Whether a branch must be written as {-...}: bare, the engine would split it or run it otherwise. That is when it
 * has a separator outside braces, a {_:...}, {dequote:...} or {mlx_view...} outside braces, ends with "#" (it would
 * quote the separator after it), or has "#:" outside braces (read back, a bare branch shows it as ":").
 * @param {string} text the branch as the editor shows it
 * @param {function} scan the lexer
 * @returns {boolean} false for unpaired braces too - nothing helps those, they are written as they are
 */
export function needsWrap(text, scan) {
    const read = bare(text, scan);
    if (!read) {
        return false;
    }
    return !!read.seps.length || (unquote(text, scan) !== text) || unquotedIn(read, text) || text.endsWith('#');
}

/** @param {Variant} variant @param {number} index of pars @param {string} value as the editor shows it */
export function setParam(variant, index, value) {
    variant.pars[index] = String(value).trim();
}

/** @param {Code} code @param {string} text */
export function setCode(code, text) {
    code.text = text;
}

/** @param {Body} body @param {string} name '' for none */
export function setName(body, name) {
    // the reader takes no braces or line ends in a name
    body.name = String(name).replace(/[{}\n]/g, '').trim();
}

/** the parameter names of a branching command, head first; group - it has options */
function paramsOf(cmd, commands) {
    const entry = commands.get(cmd);
    if (!isBranching(entry)) {
        throw new Error(`{${cmd}} is no branching command`);
    }
    const shape = shapeOf(entry);
    return { names: [...shape.head, ...(shape.option ?? [])], head: shape.head.length, group: !!shape.option };
}

const newBody = () => ({ name: '', seq: [code('')], src: {} });
const newVariant = (cmd, pars, head, own) => ({ ...newBody(), cmd, pars, own, src: { head } });

// added in the editor: there is no text it was read from
const added = (body) => body.src?.text === undefined;

/**
 * A new option of the command of the variant, right below it, with the same head.
 * @param {Branching} branching
 * @param {number} index of the variant
 * @returns {Variant}
 */
export function addOption(branching, index) {
    const v = branching.variants[index];
    const head = v.src.head;
    if (v.pars.length === head) {
        throw new Error(`{${v.cmd}} has no options`);
    }
    const option = newVariant(v.cmd, v.pars.map((par, k) => ((k < head) ? par : '')), head, false);
    branching.variants.splice(index + 1, 0, option);
    return option;
}

/**
 * A new variant at the end, before the else: written as a further command in the else of the one before.
 * @param {Branching} branching
 * @param {string} cmd the catalog name
 * @param {Map<string, object>} commands the catalog
 * @returns {Variant}
 */
export function addVariant(branching, cmd, commands) {
    const { names, head } = paramsOf(cmd, commands);
    const v = newVariant(cmd, names.map(() => ''), head, true);
    branching.variants.push(v);
    return v;
}

/** @param {Branching} branching @returns {Body} the else, a new one when it had none */
export function addElse(branching) {
    branching.els ??= newBody();
    return branching.els;
}

/**
 * @typedef {{index: (number|'else'), body: Body, promoted: ?Variant, was: ?object}} Removed what restore() puts back
 * @param {Branching} branching
 * @param {number|'else'} index of the variant
 * @returns {Removed}
 */
export function removeAt(branching, index) {
    if (index === 'else') {
        const body = branching.els;
        branching.els = null;
        return { index, body, promoted: null };
    }
    const [body] = branching.variants.splice(index, 1);
    const next = branching.variants[index];
    // the options of a deleted command stay a command of their own: joined to a command before with the same head,
    // they would print the same, but the text would change more than the user did
    const promoted = (body.own && next && !next.own) ? next : null;
    let was = null;
    if (promoted) {
        // it starts the command where the deleted one stood: with its white space, and its spelling when the same
        promoted.own = true;
        was = { cmd: promoted.src.cmd, around: promoted.src.around };
        promoted.src.around = body.src.around;
        promoted.src.cmd = (body.cmd === promoted.cmd) ? body.src.cmd : undefined;
    }
    return { index, body, promoted, was };
}

/** @param {Branching} branching @param {Removed} removed undoes removeAt() */
export function restore(branching, removed) {
    if (removed.index === 'else') {
        branching.els = removed.body;
        return;
    }
    if (removed.promoted) {
        removed.promoted.own = false;
        Object.assign(removed.promoted.src, removed.was);
    }
    branching.variants.splice(Math.min(removed.index, branching.variants.length), 0, removed.body);
}

/**
 * Another command of the variant: the parameters named the same in both stay, the others are dropped.
 * @param {Variant} variant
 * @param {string} cmd the catalog name
 * @param {Map<string, object>} commands the catalog
 */
export function setCommand(variant, cmd, commands) {
    const to = paramsOf(cmd, commands);
    if (cmd === variant.cmd) {
        return;
    }
    const from = paramsOf(variant.cmd, commands).names;
    variant.pars = to.names.map((name) => variant.pars[from.indexOf(name)] ?? '');
    variant.cmd = cmd;
    variant.own ||= !to.group;   // a command without options is no option of the one before
    variant.src = { ...variant.src, head: to.head, pars: undefined, shown: undefined };   // written anew
}

/**
 * A new branching with one empty variant. It is written once it has something of its own, and then on its own lines,
 * so that the text reads back as the same tree.
 * @param {Seq} seq
 * @param {number} at index of the block (code or branching) the new branching follows
 * @param {string} cmd the catalog name
 * @param {Map<string, object>} commands the catalog
 * @returns {Branching}
 */
export function insertBranching(seq, at, cmd, commands) {
    const branching = { k: 'if', variants: [], els: null };
    addVariant(branching, cmd, commands);
    seq.splice(at + 1, 0, ...((seq[at].k === 'code') ? [branching, code('')] : [code(''), branching]));
    return branching;
}

/**
 * A code block left by the user: a branching typed into it alone on its lines becomes a node of the tree.
 * @param {Seq} seq
 * @param {number} index of the code block
 * @param {function} scan the lexer
 * @param {Map<string, object>} commands the catalog
 * @returns {boolean} some branching was found
 */
export function rereadCode(seq, index, scan, commands) {
    // read with the whole level: a branching next to the block may share a line with it, an expression opened in
    // another block may enclose it
    const marks = [];
    const text = writeIn(seq, { scan, marks }, []);
    const from = marks.find((mark) => (mark.kind === 'code') && !mark.path.length && (mark.index === index)).at;
    const block = seq[index].text;
    const found = placed(readSeq(text, scan, commands))
        .filter((b) => (b.from >= from) && (b.to <= from + block.length));
    if (!found.length) {
        return false;
    }
    const read = [];
    let at = 0;
    for (const b of found) {
        read.push(code(block.slice(at, b.from - from)), b.node);
        at = b.to - from;
    }
    read.push(code(block.slice(at)));
    seq.splice(index, 1, ...read);
    return true;
}

/** the branchings of a seq as read, with where they stand in its text */
function placed(seq) {
    const out = [];
    let at = 0;
    for (const node of seq) {
        const length = (node.k === 'code') ? node.text.length : node.src.length;
        if (node.k === 'if') {
            out.push({ node, from: at, to: at + length });
        }
        at += length;
    }
    return out;
}

/**
 * The text of the tree. What nobody changed comes back character by character - the texts as read; only a changed
 * parameter or branch is written anew, and every command around it is put together from its pieces.
 * @param {Seq} seq
 * @param {?function} scan the lexer - needed only when something was changed
 * @returns {string}
 */
export function writeSeq(seq, scan = null) {
    return writeIn(seq, { scan, marks: null }, []);
}

/**
 * What the user should fix; the text is written all the same, nothing is repaired or dropped.
 * extra / missing - braces that do not pair: in a parameter, in a branch or in the code between branchings; count of
 * them, line of the first one. resplit - a changed branching reads back otherwise (a parameter ending with "#" joins
 * the next one...), or a branching is no longer one where it stands (code on its line, an expression around it -
 * reported as the code or the branch it stands in); line of the branching. A branching broken by braces is reported
 * by the braces only.
 * @param {Seq} seq
 * @param {function} scan the lexer
 * @param {Map<string, object>} commands the catalog
 * @returns {{where: 'code'|'param'|'body', path: (number|'else')[], line: number, kind: 'extra'|'missing'|'resplit', count: number}[]}
 *          path goes down the tree as seq index, variant index or 'else', seq index... and ends with the parameter
 *          index (param), the variant index or 'else' (body) or the index of the code block (code, top level only);
 *          line in the written text, from 1
 */
export function problems(seq, scan, commands) {
    const marks = [];
    const bodies = new Map();   // branch -> the text it was written as
    const text = writeIn(seq, { scan, marks, bodies }, []);
    const raw = (body) => bodies.get(body) ?? writeBody(body, { scan, marks: null }, []);
    const lineAt = (at) => text.slice(0, at).split('\n').length;
    const found = [];
    const braces = (pieces, where, path) => {
        const all = pieces.map((piece) => piece.text).join('');
        for (const [kind, at] of Object.entries(unpaired(all, scan))) {
            if (!at.length) {
                continue;
            }
            let start = 0;
            const piece = pieces.find((p) => (at[0] < (start += p.text.length)));
            const from = start - piece.text.length;
            found.push({ where, path: path ?? [piece.index], line: lineAt(piece.at + at[0] - from), kind, count: at.length });
        }
    };
    // code of one level as a whole: the code before a branching may open what the code after it closes (CSS)
    const levels = new Map();
    for (const mark of marks) {
        if (mark.kind === 'param') {
            braces([mark], 'param', mark.path);
        } else if (mark.kind === 'code') {
            const key = JSON.stringify(mark.path);
            levels.set(key, [...(levels.get(key) ?? []), mark]);
        }
    }
    for (const pieces of levels.values()) {
        const path = pieces[0].path;
        braces(pieces, path.length ? 'body' : 'code', path.length ? path : null);
    }
    const reported = (path) => found.some((f) => path.every((step, k) => f.path[k] === step));
    for (const { kind, branching, path, at, written } of marks) {
        if ((kind !== 'if') || (written === branching.src) || reported(path)) {
            continue;
        }
        const back = readSeq(written, scan, commands);
        const read = ((back.length === 3) && (back[1].k === 'if')) ? back[1] : null;
        const part = differs(branching, read, scan, commands, raw);
        if (part) {
            found.push({ where: part.where, path: [...path, ...part.path], line: lineAt(at), kind: 'resplit', count: 1 });
        }
    }
    // each branching must still read as one where it stands in its level
    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
    const bracesAt = (path) => found.some((f) => (f.kind !== 'resplit')
        && (path.length ? ((f.where === 'body') && same(f.path, path)) : (f.where === 'code')));
    for (const { kind, path, at, text: level, nodes } of marks) {
        if ((kind !== 'level') || bracesAt(path)) {
            continue;
        }
        const read = new Set(placed(readSeq(level, scan, commands)).map((b) => `${b.from}:${b.to}`));
        for (const { i, from, to } of nodes) {
            if (read.has(`${from}:${to}`) || reported([...path, i])) {
                continue;
            }
            // the code block that shares its line, else the one before - the expression around it opens there
            const start = level.lastIndexOf('\n', from - 1) + 1;
            const end = level.indexOf('\n', to);
            const after = LINE_SPACE.test(level.slice(start, from))
                && !LINE_SPACE.test(level.slice(to, (end < 0) ? level.length : end));
            const where = path.length ? { where: 'body', path } : { where: 'code', path: [after ? i + 1 : i - 1] };
            found.push({ ...where, line: lineAt(at + from), kind: 'resplit', count: 1 });
        }
    }
    return found;
}

/** positions of the braces the lexer pairs with none */
function unpaired(text, scan) {
    const paired = new Set(scan(text).flatMap((span) => [span.from, span.to - 1]));
    const out = { extra: [], missing: [] };
    for (let i = 0; i < text.length; i++) {
        if (!paired.has(i) && ((text[i] === '{') || (text[i] === '}'))) {
            out[(text[i] === '{') ? 'missing' : 'extra'].push(i);
        }
    }
    return out;
}

/**
 * The first part of the branching that the text read back has otherwise. Branches are compared as written: one that
 * reads back with another name or another {-...} prints the same.
 */
function differs(branching, back, scan, commands, raw) {
    const { variants: mine, els, elsPath } = chain(branching, scan, commands, raw, []);
    const theirs = back ? chain(back, scan, commands, raw, []) : { variants: [], els: null };
    const sameBody = (a, b) => raw(a) === b.src.text;
    for (const [n, { v, path, loose }] of mine.entries()) {
        const w = theirs.variants[n]?.v;
        if (!w) {
            return firstChanged(mine.slice(n), elsPath, scan);   // it read back as code or with fewer variants
        }
        const k = v.pars.findIndex((par, j) => par !== w.pars[j]);
        if ((w.cmd !== v.cmd) || (k >= 0) || (w.pars.length !== v.pars.length)) {
            return loose ? { where: 'body', path } : { where: 'param', path: [...path, Math.max(k, 0)] };
        }
        if (!sameBody(v, w)) {
            return { where: 'body', path };
        }
    }
    const same = (theirs.variants.length === mine.length) && (!theirs.els === !els)
        && (!els || sameBody(els, theirs.els));
    return same ? null : { where: 'body', path: elsPath };
}

/**
 * The variants written, each with its path from the branching, and the else; raw - the text a branch was written as.
 * An else written as just one more branching reads back as further variants of this one - the engine prints the
 * same - so its variants continue the list. An else typed as code is read for that (loose: its variants have the
 * path of the else).
 */
function chain(branching, scan, commands, raw, at, loose = null) {
    const variants = written(branching, scan)
        .map((i) => ({ v: branching.variants[i], path: loose ?? [...at, i], loose }));
    const els = writtenElse(branching, scan);
    const inner = els && soleBranching(els, raw(els), scan, commands);
    if (inner) {
        const tree = (inner === els.seq[1]);
        const rest = chain(inner, scan, commands, raw, [...at, 'else', 1], tree ? loose : (loose ?? [...at, 'else']));
        return { ...rest, variants: [...variants, ...rest.variants] };
    }
    return { variants, els, elsPath: loose ?? [...at, 'else'] };
}

const writtenElse = (branching, scan) => (writesBody(branching.els, scan) ? branching.els : null);

/** the branching an else is when it is written as one command alone - the reader takes that for the next variant */
function soleBranching(els, text, scan, commands) {
    const read = readSeq(text, scan, commands);
    if ((read.length !== 3) || read[0].text.trim() || read[2].text.trim()) {
        return null;
    }
    const [before, inner, after] = els.seq;
    const tree = (els.seq.length === 3) && (inner.k === 'if') && !before.text.trim() && !after.text.trim();
    return tree ? inner : read[1];
}

/** the first piece written anew among the variants */
function firstChanged(variants, elsPath, scan) {
    for (const { v, path } of variants) {
        const k = v.pars.findIndex((par, j) => par !== v.src.shown?.[j]);
        if (k >= 0) {
            return { where: 'param', path: [...path, k] };
        }
        if ((v.name !== v.src.name) || (writeSeq(v.seq, scan) !== v.src.code)) {
            return { where: 'body', path };
        }
    }
    return { where: 'body', path: elsPath };
}

/** the variant is written: read from the text always, added once it has a parameter or code of its own */
function writes(v, scan) {
    return !added(v) || v.pars.slice(v.own ? 0 : v.src.head).some((par) => par !== '') || writesBody(v, scan);
}

function writesBody(body, scan) {
    return !!body && (!added(body) || !!writeSeq(body.seq, scan).trim());
}

/** indexes of the variants written */
function written(branching, scan) {
    return branching.variants.flatMap((v, i) => (writes(v, scan) ? [i] : []));
}

// ctx: {scan, marks} - marks, when collected, are the branchings, parameters and code blocks written, each with its
// offset in the text
const nested = (ctx) => ({ ...ctx, marks: ctx.marks && [] });

function adopt(ctx, inner, by) {
    ctx.marks?.push(...inner.marks.map((mark) => ({ ...mark, at: mark.at + by })));
}

function lexer(ctx) {
    if (!ctx.scan) {
        throw new Error('A changed tree is written with the lexer (scan)');
    }
    return ctx.scan;
}

function writeIn(seq, ctx, path) {
    let out = '';
    let alone = false;   // a new branching was written: it must end its line, it would be read back as code otherwise
    const nodes = [];    // the branchings written, where they stand in the text of this level
    seq.forEach((node, i) => {
        if (node.k === 'code') {
            if (alone && /^[ \t]*[^ \t\n]/.test(node.text)) {
                out += '\n';
            }
            alone &&= /^[ \t]*$/.test(node.text);
            ctx.marks?.push({ kind: 'code', path, index: i, at: out.length, text: node.text });
            out += node.text;
            return;
        }
        const inner = nested(ctx);
        const { text, plain } = writeBranching(node, inner, [...path, i]);
        const fresh = !plain && (node.src === undefined);
        if (plain ? (alone && /^[ \t]*[^ \t\n]/.test(text)) : ((alone || fresh) && !/(^|\n)[ \t]*$/.test(out))) {
            out += '\n';
        }
        alone = fresh || (plain && alone && /^[ \t]*$/.test(text));
        if (!plain) {
            ctx.marks?.push({ kind: 'if', branching: node, path: [...path, i], at: out.length, written: text });
            nodes.push({ i, from: out.length, to: out.length + text.length });
        }
        adopt(ctx, inner, out.length);
        out += text;
    });
    if (nodes.length) {
        ctx.marks?.push({ kind: 'level', path, at: 0, text: out, nodes });
    }
    return out;
}

/** a further option of the command before: read or added as one, with the same head */
function sameHead(prev, v) {
    const head = v.src.head;
    return !v.own && (prev.cmd === v.cmd) && v.pars.slice(0, head).every((par, k) => par === prev.pars[k]);
}

/** plain - no variant is written, the text is only that of the else (or none) */
function writeBranching(branching, ctx, path) {
    const kept = written(branching, ctx.scan);
    const els = writesBody(branching.els, ctx.scan) ? branching.els : null;
    if (!kept.length) {
        const inner = nested(ctx);
        const text = els ? writeIn(els.seq, inner, [...path, 'else']) : '';
        adopt(ctx, inner, 0);
        return { text, plain: true };
    }
    const groups = [];
    kept.forEach((i) => {
        const group = groups.at(-1);
        if (group && sameHead(branching.variants[group.at(-1)], branching.variants[i])) {
            group.push(i);
        } else {
            groups.push([i]);
        }
    });
    // the text in order: the strings of the commands and the pieces - parameters and branches - with ":" between
    const items = [];
    const piece = (item) => {
        if (typeof items.at(-1) === 'object') {
            items.push(':');
        }
        items.push(item);
    };
    const put = (v, i, k) => piece({ text: writeParam(v, k, ctx), path: [...path, i, k] });
    const putBody = (body, key) => {
        const write = (wrap) => {
            const inner = nested(ctx);
            return { text: writeBody(body, inner, [...path, key], wrap), inner };
        };
        piece({ ...write(false), write, body });
    };
    // each next command stands in the else branch of the one before, with the white space it had around there
    const after = [];
    groups.forEach((group, n) => {
        const first = branching.variants[group[0]];
        const around = (n && first.own && first.src.around) || ['', ''];
        const spelled = first.own ? first.src.cmd : null;
        const name = (spelled?.toLowerCase() === first.cmd) ? spelled : first.cmd;
        items.push((n ? ':' + around[0] : '') + '{' + name + ':');
        after.push(around[1]);
        const head = first.src.head;
        first.pars.slice(0, head).forEach((_, k) => put(first, group[0], k));
        for (const i of group) {
            const v = branching.variants[i];
            v.pars.slice(head).forEach((_, k) => put(v, i, head + k));
            putBody(v, i);
        }
    });
    if (els) {
        putBody(els, 'else');
    }
    const close = after.toReversed().map((space) => '}' + space).join('');
    if (ctx.scan && ((items.map((item) => item.text ?? item).join('') + close) !== branching.src)) {
        keepSeparators(items, ctx.scan);
    }
    let out = '';
    for (const item of items) {
        if (item.path) {
            ctx.marks?.push({ kind: 'param', path: item.path, at: out.length, text: item.text });
        } else if (item.inner) {
            adopt(ctx, item.inner, out.length);
            ctx.bodies?.set(item.body, item.text);
        }
        out += item.text ?? item;
    }
    return { text: out + close, plain: false };
}

/**
 * A branch whose end would join the separator after it (it ends with "#") is written as {-...} - one that stood last
 * before, or was changed. A separator lost to both pieces together (the "tp" + "//" of http://) is not helped by
 * {-...}: the engine then expands the braces before it splits. That, and a parameter, the text keeps as it is and
 * problems() reports.
 */
function keepSeparators(items, scan) {
    items.forEach((item, n) => {
        const next = items[n + 1];
        if (item.write && (typeof next === 'string') && next.startsWith(':')
            && (bare(item.text + ':', scan)?.seps.includes(item.text.length) === false)) {
            Object.assign(item, item.write(true));
        }
    });
}

function writeParam(v, k, ctx) {
    const raw = v.src.pars?.[k];
    if ((raw !== undefined) && (v.pars[k] === v.src.shown[k])) {
        return raw;
    }
    // keep the white space the parameter had around - it may lay the command out on lines
    const was = raw ?? '';
    const lead = was.slice(0, was.length - was.trimStart().length);
    const trail = was.slice(lead.length + was.trim().length);
    return lead + quote(v.pars[k], lexer(ctx)) + trail;
}

/** wrap - write it as {-...} even when it could stand bare */
function writeBody(body, ctx, path, wrap = false) {
    const inner = nested(ctx);
    const code = writeIn(body.seq, inner, path);
    const src = body.src ?? {};
    if (!wrap && (src.text !== undefined) && (body.name === src.name) && (code === src.code)) {
        return src.text;
    }
    // no line end after the name: a comment prints nothing, a line end would be printed
    const at = Math.min(src.nameAt ?? 0, code.length - code.trimStart().length);
    const name = body.name ? `{# ${body.name}}` : '';
    const text = code.slice(0, at) + name + code.slice(at);
    wrap ||= needsWrap(text, lexer(ctx));
    const [lead, trail] = src.wrap ?? ['', ''];
    const before = lead + (wrap ? WRAP : '');
    adopt(ctx, inner, before.length + name.length);
    return before + text + (wrap ? '}' : '') + trail;
}
