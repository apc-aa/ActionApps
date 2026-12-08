/*
 * The import detail page (admin/se_dataimport.php): asks before a form marked data-aa-confirm is sent,
 * opens the closed section the address points at, filters the rows of a table by a box marked
 * data-aa-filter, and follows a running run - while the page is visible it asks for the run's progress every 5 s and,
 * when it differs from what the page shows, replaces the parts marked data-aa-live it has - each tab of
 * the page shows only some - by freshly rendered ones; the tab of the runs reloads itself while a run goes on
 * from the page, but not over a field being filled in. Nothing of the progress JSON goes into the page:
 * the server renders and escapes it.
 *
 * Copyright (C) 2026 Association for Progressive Communications, https://www.apc.org/
 * GNU General Public License version 2 or later.
 */
(() => {
    'use strict';

    const POLL_MS = 5000;
    const MAX_MS  = 60000;

    // delegated, so the forms of a replaced section behave as the first ones
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        const question = form.dataset.aaConfirm;
        if (question && !confirm(question)) {
            e.preventDefault();
            form.classList.remove('aa-updating');
            return;
        }
        // the catalog sends one entry: only its row waits, the rest of the table stays readable
        const row = form.classList.contains('aa-import-adopt') ? e.submitter?.closest('tr') : null;
        (row ? row.querySelectorAll('td') : [form]).forEach((el) => el.classList.add('aa-updating'));
    });
    // back from the bfcache the page's guard unlocks the forms, this the rows
    window.addEventListener('pageshow', (e) => {
        if (e.persisted) {
            document.querySelectorAll('td.aa-updating').forEach((td) => td.classList.remove('aa-updating'));
        }
    });

    /** opens the details the element of id #$hash is in, and the details it is */
    const openHash = (hash) => {
        let box = null;
        try {
            box = hash ? document.getElementById(decodeURIComponent(hash.slice(1))) : null;
        } catch {
            // a malformed escape names nothing to open
        }
        for (let d = box?.closest('details'); d; d = d.parentElement?.closest('details')) {
            d.open = true;
        }
    };

    // a link to a closed list (the item errors of a run) opens it, and its section, before it scrolls there
    document.addEventListener('click', (e) => {
        const link = (e.target instanceof Element) ? e.target.closest('a[data-aa-open]') : null;
        if (link) {
            openHash(link.hash);
        }
    });
    // the catalog is closed by default; the return after its Add or Update points at it
    window.addEventListener('hashchange', () => openHash(location.hash));

    // without diacritics, so "pocet" finds "Počet"
    const fold = (text) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

    /** shows the rows of the table of $box that have all the words of its search box and, when its
     *  checkbox is on, can be added; the button cell does not count - every row has "Add" or "Update" */
    const applyFilter = (box) => {
        const table = document.getElementById(box.dataset.aaFilter);
        if (!table) {
            return;
        }
        const words = fold(box.querySelector('input[type="search"]')?.value ?? '').split(/\s+/).filter(Boolean);
        const only  = box.querySelector('input[type="checkbox"]')?.checked ?? false;
        const rows  = [...(table.tBodies[0]?.rows ?? [])];
        let shown   = 0;
        rows.forEach((tr) => {
            const text = fold([...tr.cells].filter((td) => !td.querySelector('button')).map((td) => td.textContent).join(' '));
            tr.hidden  = (only && (tr.dataset.addable !== 'yes')) || !words.every((w) => text.includes(w));
            shown     += tr.hidden ? 0 : 1;
        });
        const out = box.querySelector('output');
        if (out) {
            out.textContent = (box.dataset.aaShown ?? '').replace('%1', String(shown)).replace('%2', String(rows.length));
        }
    };

    document.addEventListener('input', (e) => {
        const box = (e.target instanceof Element) ? e.target.closest('[data-aa-filter]') : null;
        if (box) {
            applyFilter(box);
        }
    });

    /** what the user set in a section stays in its fresh copy: open details, chosen options */
    const keepState = (old, fresh) => {
        // the place of the unfinished run is a section only while there is one
        if ((old instanceof HTMLDetailsElement) && (fresh instanceof HTMLDetailsElement)) {
            fresh.open = old.open;
        }
        old.querySelectorAll('details[id]').forEach((d) => {
            const twin = fresh.querySelector('#' + CSS.escape(d.id));
            if (twin) {
                twin.open = d.open;
            }
        });
        old.querySelectorAll('select[name]').forEach((s) => {
            const twin = fresh.querySelector('select[name="' + CSS.escape(s.name) + '"]');
            if (twin && [...twin.options].some((o) => o.value === s.value)) {
                twin.value = s.value;
            }
        });
    };

    /** a button by what it sends - the action of its form, its own name and value */
    const buttonKey = (b) => [b.form?.querySelector('input[name="action"]')?.value ?? '', b.name, b.value].join('\n');

    /** where the focus that was on $el in the replaced section goes in the fresh one $section */
    const focusTwin = (el, section) => {
        let twin = null;
        if (el.matches('summary')) {
            const d = el.closest('details');
            twin = ((d.id === '') || (d.id === section.id)) ? null : section.querySelector('#' + CSS.escape(d.id) + ' > summary');
        } else if (el.matches('select[name]')) {
            twin = section.querySelector('select[name="' + CSS.escape(el.name) + '"]');
        } else if (el.matches('button')) {
            twin = [...section.querySelectorAll('button')].find((b) => !b.disabled && (buttonKey(b) === buttonKey(el)));
        }
        (twin ?? section.querySelector(':scope > summary'))?.focus({preventScroll: true});
    };

    const follow = () => {
        // the page renders it only while a run goes on by itself
        let live = document.getElementById('aa-import-live');
        if (!live?.dataset.aaProgress || !live.dataset.aaSections) {
            return;
        }
        const visible   = () => document.visibilityState === 'visible';
        const canonical = (json) => {
            try {
                return JSON.stringify(JSON.parse(json ?? ''));
            } catch {
                return null;
            }
        };
        let shown   = canonical(live.dataset.aaShown);   // the progress the sections show
        let delay   = POLL_MS;
        let timer   = null;
        let busy    = false;
        let stopped = false;

        const schedule = () => {
            if (!stopped && !busy && (timer === null) && visible()) {
                timer = setTimeout(poll, delay);
            }
        };

        // the session is gone or the run is no longer the user's: only a reload helps
        const outdated = () => {
            stopped = true;
            live.classList.add('aa-err');
            live.textContent = live.dataset.aaStale ?? '';
        };

        /** @return {Promise<boolean>} whether the page now shows a fresh state */
        const refresh = async () => {
            const res = await fetch(live.dataset.aaSections, {credentials: 'same-origin', cache: 'no-store'});
            if ((res.status === 401) || (res.status === 403)) {
                outdated();
                return false;
            }
            if (!res.ok) {
                return false;
            }
            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            if (!doc.querySelector('[data-aa-live]')) {
                return false;
            }
            const active = document.activeElement;
            let skipped  = false;
            document.querySelectorAll('[data-aa-live]').forEach((old) => {
                const fresh = doc.getElementById(old.id);
                if (!fresh?.matches('[data-aa-live]')) {
                    return;
                }
                const focused = old.contains(active) ? active : null;
                // text being typed stays as it is; the section comes again with the next change
                if (focused?.matches('input, textarea')) {
                    skipped = true;
                    return;
                }
                const node = document.adoptNode(fresh);
                keepState(old, node);
                old.replaceWith(node);
                if (focused) {
                    focusTwin(focused, node);
                }
            });
            // the run the fresh page follows: none once it is over, another one started right after
            const next = doc.getElementById('aa-import-live');
            if (next) {
                const node = document.adoptNode(next);
                live.replaceWith(node);
                live  = node;
                shown = canonical(live.dataset.aaShown);
            } else if (!skipped) {
                live.remove();
                stopped = true;
            }
            // a finished run with a section left out keeps polling: the next answer refreshes it again
            return true;
        };

        const poll = async () => {
            timer = null;
            if (stopped || busy || !visible()) {
                return;
            }
            busy = true;
            let ok = false;
            try {
                const res = await fetch(live.dataset.aaProgress, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}});
                if ((res.status === 401) || (res.status === 403)) {
                    outdated();
                } else if (res.ok) {
                    const progress = await res.json();
                    ok = ((progress.state === 'running') && (JSON.stringify(progress) === shown)) || await refresh();
                }
            } catch {
                // a lost connection or a broken answer: the next poll waits longer
            } finally {
                busy = false;
            }
            delay = ok ? POLL_MS : Math.min(delay * 2, MAX_MS);
            schedule();
        };

        document.addEventListener('visibilitychange', schedule);
        schedule();
    };

    /** a field the user changed and did not send */
    const changed = (el) => {
        if (el instanceof HTMLSelectElement) {
            // without an option marked selected the browser shows one of its own - no change
            const options = [...el.options];
            return options.some((o) => o.defaultSelected) && options.some((o) => o.selected !== o.defaultSelected);
        }
        if ((el.type === 'checkbox') || (el.type === 'radio')) {
            return el.checked !== el.defaultChecked;
        }
        return !['hidden', 'button', 'submit', 'reset'].includes(el.type) && (el.value !== el.defaultValue);
    };

    /** a form of the page being filled in; the live parts keep their fields themselves (keepState()), a filter is no data */
    const edited = () => [...document.querySelectorAll('.aa-page-section :is(input, textarea, select)')]
        .some((el) => !el.closest('[data-aa-live], [data-aa-filter]') && changed(el));

    /** the page reloads itself while a run goes on from it - later, while a reload would lose what is being filled in */
    const reloadLater = () => {
        const seconds = Number(document.querySelector('meta[name="aa-import-reload"]')?.content);
        if (!(seconds > 0)) {
            return;
        }
        const tick = () => (edited() ? setTimeout(tick, seconds * 1000) : location.reload());
        setTimeout(tick, seconds * 1000);
    };

    const start = () => {
        openHash(location.hash);
        // without the script the filter would do nothing, so it shows only with it
        document.querySelectorAll('[data-aa-filter]').forEach((box) => {
            box.hidden = false;
            applyFilter(box);
        });
        follow();
        reloadLater();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
