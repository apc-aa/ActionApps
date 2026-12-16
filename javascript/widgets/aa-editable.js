/**
 * {editable}: in-place editing of item fields on a page.
 *
 *   <div contenteditable=true data-aa-id="<item>" data-aa-field="<field>" data-aa-index="0">…</div>
 *
 * A block element gets TinyMCE inline when it first gets focus; a <span> (single-line field)
 * stays a plain contenteditable - TinyMCE inline needs a block to put paragraphs in. So does
 * an element with data-aa-html="0": its value is plain text, edited and saved as text. Every
 * change dispatches "aa-editable-change" on document (the page then offers its save button);
 * AA_SaveEditors() reads el.aaEditor and saves all changed fields in one request.
 */

// Carry our own ?v= over, so one AA_JS_VERSION bump busts the bundle too.
const BUNDLE_URL = (() => {
    const self = new URL(import.meta.url);
    const url  = new URL('../tinymce8.min.js', self);
    url.search = self.search;
    return url;
})();

// CKEditor 4 loaded by an old template would make every contenteditable its own inline editor as well
if (window.CKEDITOR) {
    window.CKEDITOR.disableAutoInline = true;
}

const changed = el => document.dispatchEvent(new CustomEvent('aa-editable-change', { detail: el }));

/**
 * The text of a plain-text field as the page shows it: a <br> or a block (browsers put a new
 * line into a <div>) ends a line, a newline of the source is only a space. innerText would
 * count an empty line typed with Enter (<div><br></div>) twice. CRLF, as a form sends lines.
 */
function plainText(el) {
    let text = '';
    const lineStart = () => (text === '') || text.endsWith('\n');
    const walk = (node) => {
        for (const child of node.childNodes) {
            if (child.nodeType === Node.TEXT_NODE) {
                child.data.split(/\r?\n/).forEach((part, i) => {
                    text += ((i > 0) && !lineStart() ? ' ' : '') + part;
                });
            } else if (child.localName === 'br') {
                text += '\n';
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                const display = getComputedStyle(child).display;
                if (display === 'none') {
                    continue;
                }
                const block = !display.startsWith('inline') && (display !== 'contents');
                if (block && !lineStart()) {
                    text += '\n';
                }
                walk(child);
                if (block && !lineStart()) {
                    text += '\n';
                }
            }
        }
    };
    walk(el);
    // the break after the last line is the browser's, not the visitor's
    return text.replace(/\n$/, '').replace(/\n/g, '\r\n');
}

function plainEditor(el, saved = el.innerHTML) {
    el.addEventListener('input', () => changed(el));
    return {
        isDirty: () => el.innerHTML !== saved,
        getContent: () => el.innerHTML,
        // for a field with data-aa-html="0" - AA_SaveEditors() sends it without the HTML flag
        getText: () => plainText(el),
        markSaved: () => { saved = el.innerHTML; },
    };
}

/**
 * The caret as the count of non-space characters before it: starting the editor rebuilds the
 * element without the whitespace between blocks, and the clicked position would be lost.
 * afterChar - right after a character of its text node, else before the next one.
 */
function caretIn(el) {
    const sel  = getSelection();
    const node = sel.focusNode;
    // off text (an empty line, by an image) it cannot be counted - TinyMCE's start is no worse
    if (node?.nodeType !== Node.TEXT_NODE || !el.contains(node)) {
        return null;
    }
    const range = document.createRange();
    range.setStart(el, 0);
    range.setEnd(node, sel.focusOffset);
    return {
        chars: range.toString().replace(/\s/g, '').length,
        afterChar: /\S/.test(node.data[sel.focusOffset - 1] ?? ''),
    };
}

function placeCaret(el, { chars, afterChar }) {
    const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
    let n   = 0;
    let end = null;
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        for (let i = 0; i < node.length; i++) {
            if (/\s/.test(node.data[i])) {
                continue;
            }
            if (afterChar ? ++n === chars : ++n > chars) {
                getSelection().collapse(node, afterChar ? i + 1 : i);
                return;
            }
            end = [node, i + 1];
        }
    }
    if (end) {
        getSelection().collapse(...end);       // nothing follows: behind the last character
    }
}

document.addEventListener('focusin', async (e) => {
    const el = e.target.closest?.('[contenteditable][data-aa-field]');
    if (!el || el.aaEditor || el.aaEditorLoading) {
        return;
    }
    if ((el.localName === 'span') || (el.dataset.aaHtml === '0')) {
        el.aaEditor = plainEditor(el);
        return;
    }
    el.aaEditorLoading = true;
    const before = el.innerHTML;               // what is typed while the editor loads is an edit too
    try {
        const { createRichEditor } = await import(BUNDLE_URL);
        const caret = caretIn(el);
        el.aaEditor = await createRichEditor(el, {
            inline: true,
            uiLang: document.documentElement.lang,
            onEdit: () => changed(el),
        });
        if (caret) {
            placeCaret(el, caret);
        }
        el.aaEditor.focus();
    } catch (error) {
        console.error('aa-editable: could not start the editor', error);
        el.aaEditor = plainEditor(el, before);  // still editable and saved, without the toolbar
        if (el.aaEditor.isDirty()) {
            changed(el);
        }
    } finally {
        el.aaEditorLoading = false;
    }
});
