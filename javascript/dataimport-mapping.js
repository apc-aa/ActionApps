// The mapping form of the import detail page (admin/se_dataimport.php). Each field row shows only the
// inputs of the kind chosen in its "From" select, and a click on a source column puts its {index:...}
// into the expression the cursor was in last. Without the script all inputs show and the form works.

/** value with text in place of the selection start-end; caret = where the cursor goes, after the text
 *  @returns {{value: string, caret: number}} */
export const insertAt = (value, start, end, text) => {
    const from = Math.min(Math.max(0, Math.min(start, end)), value.length);
    const to = Math.min(Math.max(from, start, end), value.length);
    return { value: value.slice(0, from) + text + value.slice(to), caret: from + text.length };
};

/** the kinds an input belongs to - data-aa-kind is a space-separated list */
export const kindsOf = (attr) => (attr ?? '').split(' ').filter(Boolean);

/** the expression a column click goes into: the last one with the cursor, unless it is gone or hidden
 *  now - its row switched to another kind, which would save the text unseen or drop it */
export const usableExpr = (el) => ((el?.isConnected && !el.closest('[hidden]')) ? el : null);

const KIND = 'select[name$="[kind]"]';

/** shows only the inputs of the row's chosen kind */
const applyKind = (row) => {
    const kind = row.querySelector(KIND)?.value ?? '';
    row.querySelectorAll('.aa-import-in[data-aa-kind]').forEach((label) => {
        label.hidden = !kindsOf(label.dataset.aaKind).includes(kind);
    });
};

const form = globalThis.document?.getElementById('aa-import-mapform');
if (form) {
    form.querySelectorAll('tr[data-aa-field]').forEach(applyKind);
    // a dry run reads the saved mapping: said only once the form differs from it
    const unsaved = form.querySelector('.aa-import-unsaved');
    // Run stores items with the saved mapping: off once the form differs from it, a save brings it back
    const run = form.querySelector('[form="aa-import-maprun"]');
    form.addEventListener('input', () => {
        if (unsaved) {
            unsaved.hidden = false;
        }
        if (run && !run.disabled) {
            run.disabled = true;
            run.title = unsaved?.textContent ?? '';
        }
    });
    form.addEventListener('change', (e) => {
        const row = (e.target instanceof Element) && e.target.matches(KIND) ? e.target.closest('tr[data-aa-field]') : null;
        if (row) {
            applyKind(row);
        }
    });

    // the column list stands outside the form, so the click is caught on the document
    let lastExpr = null;
    form.addEventListener('focusin', (e) => {
        if ((e.target instanceof HTMLTextAreaElement) && e.target.matches('[data-aa-expr]')) {
            lastExpr = e.target;
        }
    });
    document.addEventListener('click', (e) => {
        const button = (e.target instanceof Element) ? e.target.closest('button.aa-import-col[data-aa-insert]') : null;
        if (!button) {
            return;
        }
        e.preventDefault();
        const expr = usableExpr(lastExpr);
        if (!expr) {
            return;
        }
        const { value, caret } = insertAt(expr.value, expr.selectionStart, expr.selectionEnd, button.dataset.aaInsert ?? '');
        expr.value = value;
        expr.focus();
        expr.setSelectionRange(caret, caret);
        expr.dispatchEvent(new Event('input', { bubbles: true }));
    });
}
