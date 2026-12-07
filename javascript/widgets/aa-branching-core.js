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
 * what nobody changed is written back as it was. It is internal to this module; change the tree by setParam(),
 * setCode() and setName().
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

/** the branching command of the span with its parameters, null when it is none or its count does not fit */
function commandOf(text, span, commands) {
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
    return fits ? { cmd: written.toLowerCase(), written, head, group, options, params } : null;
}

function branchingOf(text, span, byFrom, scan, commands) {
    let command = commandOf(text, span, commands);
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
        command = (next?.to === from + inner.length) ? commandOf(text, next, commands) : null;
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

// The engine leaves the output of these unquoted, so colons in it would split a bare branch.
const UNQUOTED = /^\{(?:_|dequote):/;

/**
 * Whether a branch must be written as {-...}: bare, the engine would split it or run it otherwise. That is when it
 * has a separator outside braces, a {_:...} or {dequote:...} outside braces, ends with "#" (it would quote the
 * separator after it), or has "#:" outside braces (read back, a bare branch shows it as ":").
 * @param {string} text the branch as the editor shows it
 * @param {function} scan the lexer
 * @returns {boolean} false for unpaired braces too - nothing helps those, they are written as they are
 */
export function needsWrap(text, scan) {
    const read = bare(text, scan);
    if (!read) {
        return false;
    }
    if (read.seps.length || (unquote(text, scan) !== text)) {
        return true;
    }
    let end = 0;
    for (const span of read.spans) {
        if (span.from >= end) {   // outside braces
            end = span.to;
            if (UNQUOTED.test(text.slice(span.from, span.to))) {
                return true;
            }
        }
    }
    return text.endsWith('#');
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
    body.name = String(name).trim();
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
 * What would read back otherwise once written (a parameter ending with "#" joins the next one...); the text is
 * written all the same.
 * @param {Seq} seq
 * @param {function} scan the lexer
 * @param {Map<string, object>} commands the catalog
 * @returns {{where: 'param'|'body', path: (number|'else')[], line: number, kind: 'resplit', count: number}[]}
 *          path goes down the tree as seq index, variant index or 'else', seq index... and ends with the parameter
 *          index (param) or the variant index or 'else' (body); line of the branching in the written text, from 1
 */
export function problems(seq, scan, commands) {
    const marks = [];
    const text = writeIn(seq, { scan, marks }, []);
    const found = [];
    for (const { branching, path, at, written } of marks) {
        if (written === branching.src) {
            continue;
        }
        const back = readSeq(written, scan, commands);
        const part = differs(branching, ((back.length === 3) && (back[1].k === 'if')) ? back[1] : null, scan);
        if (part) {
            found.push({ where: part.where, path: [...path, ...part.path], line: text.slice(0, at).split('\n').length, kind: 'resplit', count: 1 });
        }
    }
    return found;
}

/** the first part of the branching that the text read back has otherwise */
function differs(branching, back, scan) {
    const variants = back?.variants ?? [];
    const sameBody = (a, b) => (a.name === b.name) && (writeSeq(a.seq, scan) === writeSeq(b.seq));
    for (const [i, v] of branching.variants.entries()) {
        const w = variants[i];
        if (!w) {
            return firstChanged(branching, i, scan);   // it read back as code or with fewer variants
        }
        const k = v.pars.findIndex((par, j) => par !== w.pars[j]);
        if ((w.cmd !== v.cmd) || (k >= 0) || (w.pars.length !== v.pars.length)) {
            return { where: 'param', path: [i, Math.max(k, 0)] };
        }
        if (!sameBody(v, w)) {
            return { where: 'body', path: [i] };
        }
    }
    const same = (variants.length === branching.variants.length) && (!back?.els === !branching.els)
        && (!branching.els || sameBody(branching.els, back.els));
    return same ? null : { where: 'body', path: ['else'] };
}

/** the first piece written anew, from the variant `from` on */
function firstChanged(branching, from, scan) {
    for (const [i, v] of branching.variants.entries()) {
        if (i < from) {
            continue;
        }
        const k = v.pars.findIndex((par, j) => par !== v.src.shown?.[j]);
        if (k >= 0) {
            return { where: 'param', path: [i, k] };
        }
        if ((v.name !== v.src.name) || (writeSeq(v.seq, scan) !== v.src.code)) {
            return { where: 'body', path: [i] };
        }
    }
    return { where: 'body', path: ['else'] };
}

// ctx: {scan, marks} - marks, when collected, are the branchings written, each with its offset in the text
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
    seq.forEach((node, i) => {
        if (node.k === 'code') {
            out += node.text;
            return;
        }
        const inner = nested(ctx);
        const written = writeBranching(node, inner, [...path, i]);
        ctx.marks?.push({ branching: node, path: [...path, i], at: out.length, written });
        adopt(ctx, inner, out.length);
        out += written;
    });
    return out;
}

/** a further option of the command before: read or added as one, with the same head */
function sameHead(prev, v) {
    const head = v.src.head;
    return !v.own && (prev.cmd === v.cmd) && v.pars.slice(0, head).every((par, k) => par === prev.pars[k]);
}

function writeBranching(branching, ctx, path) {
    const groups = [];
    branching.variants.forEach((v, i) => {
        const group = groups.at(-1);
        if (group && sameHead(branching.variants[group.at(-1)], v)) {
            group.push(i);
        } else {
            groups.push([i]);
        }
    });
    let out = '';
    let sep = '';
    const put = (text) => {
        out += sep + text;
        sep = ':';
    };
    const putBody = (body, key) => {
        out += sep;
        const inner = nested(ctx);
        const text = writeBody(body, inner, [...path, key]);
        adopt(ctx, inner, out.length);
        out += text;
    };
    // each next command stands in the else branch of the one before, with the white space it had around there
    const after = [];
    groups.forEach((group, n) => {
        const first = branching.variants[group[0]];
        const around = (n && first.own && first.src.around) || ['', ''];
        const written = first.own ? first.src.cmd : null;
        out += (n ? ':' + around[0] : '') + '{' + ((written?.toLowerCase() === first.cmd) ? written : first.cmd) + ':';
        after.push(around[1]);
        sep = '';
        const head = first.src.head;
        first.pars.slice(0, head).forEach((_, k) => put(writeParam(first, k, ctx)));
        for (const i of group) {
            const v = branching.variants[i];
            v.pars.slice(head).forEach((_, k) => put(writeParam(v, head + k, ctx)));
            putBody(v, i);
            sep = ':';
        }
    });
    if (branching.els) {
        putBody(branching.els, 'else');
    }
    return out + after.toReversed().map((space) => '}' + space).join('');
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

function writeBody(body, ctx, path) {
    const inner = nested(ctx);
    const code = writeIn(body.seq, inner, path);
    const src = body.src ?? {};
    if ((src.text !== undefined) && (body.name === src.name) && (code === src.code)) {
        return src.text;
    }
    // no line end after the name: a comment prints nothing, a line end would be printed
    const at = Math.min(src.nameAt ?? 0, code.length - code.trimStart().length);
    const name = body.name ? `{# ${body.name}}` : '';
    const text = code.slice(0, at) + name + code.slice(at);
    const wrap = needsWrap(text, lexer(ctx));
    const [lead, trail] = src.wrap ?? ['', ''];
    const before = lead + (wrap ? WRAP : '');
    adopt(ctx, inner, before.length + name.length);
    return before + text + (wrap ? '}' : '') + trail;
}
