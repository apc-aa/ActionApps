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
 * what nobody changed is written back as it was. It is internal to this module.
 * @typedef {(Code|Branching)[]} Seq
 * @typedef {{k: 'code', text: string}} Code
 * @typedef {{k: 'if', variants: Variant[], els: ?Body}} Branching
 * @typedef {Body & {cmd: string, pars: string[], own: boolean}} Variant cmd - the catalog name; pars - head and option
 *          parameters as the editor shows them; own - the variant starts a command, it is no further option of the one
 *          before it
 * @typedef {{name: string, seq: Seq}} Body name - the {# name} at the start of the branch, '' for none
 */

const LINE_SPACE = /^[ \t]*$/;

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
                src: { ...body.src, pars: raw, shown: [...pars], ...(own ? { cmd: written, around } : {}) },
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
    let shown = ((whole?.to === end) && (raw[lead + 1] === '-')) ? raw.slice(lead + 2, end - 1) : unquote(raw, scan);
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
    return { name, seq: readSeq(shown, scan, commands), src: { text: raw, name, code: shown } };
}

/**
 * The text with #: outside braces shown as ":". Which colons split, the lexer says - a colon outside braces that
 * does not split is either quoted by "#" or the one of "http://".
 */
function unquote(text, scan) {
    if (!text.includes('#:')) {
        return text;
    }
    const PREFIX = '{x:';
    const spans = scan(PREFIX + text + '}');
    const outer = spans[0];
    if ((outer?.from !== 0) || (outer.to !== text.length + PREFIX.length + 1)) {
        return text;   // unpaired braces - show it as it is
    }
    const inner = spans.slice(1);
    let out = '';
    let at = 0;
    for (let i = text.indexOf('#:'); i >= 0; i = text.indexOf('#:', i + 2)) {
        const colon = i + 1 + PREFIX.length;
        if (!outer.seps.includes(colon) && !inner.some((span) => (span.from < colon) && (colon < span.to))) {
            out += text.slice(at, i);
            at = i + 1;
        }
    }
    return out + text.slice(at);
}
