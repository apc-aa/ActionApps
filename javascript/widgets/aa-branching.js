/**
 * The conditions view of <aa-code branching>. aa-code.js imports it on the first switch and hands over
 * the text and a function that writes it back - never the textarea, whose events belong to the host.
 */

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
export function mount(host, { commands, text, focus, toCode }) {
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
    const root = document.createElement('div');
    root.className = 'aa-branching';
    const head = document.createElement('div');
    head.className = 'aa-branching-head';
    const code = Object.assign(document.createElement('button'), {
        type:        'button',
        textContent: labels.code ?? 'Code',
        title:       'Ctrl+Enter',
    });
    code.setAttribute('aria-keyshortcuts', 'Control+Enter');
    code.addEventListener('click', toCode);
    head.append(code);
    const pre = document.createElement('pre');
    pre.textContent = text;
    root.append(head, pre);
    host.append(root);
    if (focus) {
        code.focus();
    }

    return {
        reread(value) {
            pre.textContent = value;
        },
        focus:   () => code.focus(),
        destroy: () => root.remove(),
    };
}
