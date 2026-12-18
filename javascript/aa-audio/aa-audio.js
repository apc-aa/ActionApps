/**
 * <aa-audio> - chapters (jingle, article, appeal) on one <audio>, with timed notes; markup: AA\Audio\Chapters.
 * Events (bubbling, detail {title, index}): aa-audio:play (first start), aa-audio:ad, aa-audio:complete.
 * State attributes: ready, playing, loading, extra, ended, failed, parts. Pure functions are exported for tests.
 */

/** One chapter of each pick group, adverts only with an ad source */
export const playlist = (chapters, random, hasAds) => {
    const chosen = new Map();
    for (const chapter of chapters) {
        if (chapter.pick !== undefined && !chosen.has(chapter.pick)) {
            const group = chapters.filter((c) => c.pick === chapter.pick);
            chosen.set(chapter.pick, group[Math.min(group.length - 1, Math.floor(random() * group.length))]);
        }
    }
    return chapters.filter((c) => (c.ad ? hasAds : (c.pick === undefined || chosen.get(c.pick) === c)));
};

const mainIndex = (list) => Math.max(0, list.findIndex((c) => c.main));

const note = (name, list, index) => ({ name, title: list[index]?.title ?? '', index });

export const start = (list, mainPlaying = false) => ({
    list, index: mainPlaying ? mainIndex(list) : 0, playing: false, started: false, completed: false, done: false, adAt: -1, emit: [],
});

const advance = (s) => {
    if (s.index + 1 < s.list.length) {
        const index = s.index + 1;
        const ad = s.playing && s.list[index].ad;
        if (ad) {
            s.emit.push(note('ad', s.list, index));
        }
        return { ...s, index, adAt: ad ? index : -1 };
    }
    return { ...s, index: mainIndex(s.list), playing: false, done: true, adAt: -1 };
};

/** events: play, pause, ended, sought (a seek to the end), skip, main (also out of done); emit = events to send */
export const step = (state, event) => {
    const s = { ...state, emit: [] };
    const chapter = s.list[s.index] ?? {};
    switch (event) {
        case 'play':
            if (!s.started) {
                s.emit.push(note('play', s.list, s.index));
            }
            // a resumed advert is the same advert
            if (chapter.ad && s.adAt !== s.index) {
                s.emit.push(note('ad', s.list, s.index));
                s.adAt = s.index;
            }
            return { ...s, playing: true, started: true, done: false };
        case 'pause':
            return { ...s, playing: false };
        case 'ended':
        case 'sought':
            // paused at the end it stays there: Firefox sends ended for a paused seek, Chromium does not
            if (!s.playing) {
                return s;
            }
            if (event === 'ended' && chapter.main && !s.completed) {
                s.emit.push(note('complete', s.list, s.index));
                s.completed = true;
            }
            return advance(s);
        case 'skip':
            return chapter.main ? s : advance(s);
        case 'main':
            return { ...s, index: mainIndex(s.list), adAt: -1, done: false };
        default:
            return s;
    }
};

/** more events in a row, none of their emits lost */
export const steps = (state, ...events) => events.reduce((s, event) => {
    const next = step(s, event);
    return { ...next, emit: [...s.emit, ...next.emit] };
}, { ...state, emit: [] });

/** undefined for what the browser refuses */
const attempt = (fn) => {
    try {
        return fn();
    } catch {
        return undefined;
    }
};

export const resolve = (src, base) => (typeof src === 'string' && src !== '' && attempt(() => new URL(src, base).href)) || null;

const whole = (seconds) => (Number.isFinite(seconds) && seconds > 0 ? Math.floor(seconds) : 0);

export const clock = (seconds) => {
    const all = whole(seconds);
    const h = Math.floor(all / 3600);
    const m = Math.floor((all % 3600) / 60);
    const ss = String(all % 60).padStart(2, '0');
    return h ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`;
};

export const clockAs = (seconds, total) => {
    const shown = clock(seconds);
    const width = clock(total).length;
    return shown.length < width ? '00:00:00'.slice(-width).slice(0, width - shown.length) + shown : shown;
};

const formats = new Map();

/** Intl formatters are slow to make; undefined for a language the browser refuses */
const intl = (Format, lang, options = {}) => {
    const key = Format.name + lang + options.unit;
    formats.has(key) || formats.set(key, attempt(() => new Format(lang, options)));
    return formats.get(key);
};

export const spoken = (seconds, lang) => {
    const all = whole(seconds);
    return attempt(() => intl(Intl.ListFormat, lang, { type: 'unit', style: 'long' }).format(
        [['hour', Math.floor(all / 3600)], ['minute', Math.floor(all / 60) % 60], ['second', all % 60]]
            .filter(([unit, n]) => n || (!all && unit === 'second'))
            .map(([unit, n]) => intl(Intl.NumberFormat, lang, { style: 'unit', unit, unitDisplay: 'long' }).format(n)),
    )) ?? clock(all);
};

export const cues = (items) => items.filter((c) => Number.isFinite(c.at) && c.at >= 0).sort((a, b) => a.at - b.at);

export const cueAt = (list, t) => list.findLastIndex((c, i) => t >= c.at && t < (Number.isFinite(c.end) ? c.end : (list[i + 1]?.at ?? Infinity)));

/** has the note more to show than its part title? */
export const shows = (li) => [...li.childNodes].some((n) => (n.nodeType === 1 ? !n.matches('[data-part]') : n.textContent.trim()));

export const partsOf = (list, duration) => {
    const parts = list.filter((c) => c.title);
    return parts.map((p, k) => ({ ...p, length: Math.max(0, (parts[k + 1]?.at ?? duration) - p.at) }));
};

export const partAt = (parts, t) => Math.max(0, parts.findLastIndex((p) => t >= p.at));

export const segments = (parts, duration) => (duration > 0 && parts.length > 1
    ? parts.map((p, k) => {
        const from = k ? Math.min(p.at, duration) : 0;
        return [from / duration, Math.max(0, Math.min(parts[k + 1]?.at ?? duration, duration) - from) / duration];
    })
    : [[0, 1]]);

/** previous / next part; within the first 3 s of a part previous is the one before */
export const jump = (parts, t, way) => {
    const k = partAt(parts, t);
    return way > 0 ? parts[k + 1]?.at ?? Infinity : parts[Math.max(0, t - parts[k].at < 3 ? k - 1 : k)].at;
};

const RATES = [1, 1.25, 1.5, 2];

export const SKIP = { back: 15, forward: 30 };

const TEXTS = {
    ...Object.fromEntries('player play pause skip speed position back forward again loading error ended now paused'.split(' ').map((key) => [key, key])),
    of: '%1 / %2', part: '%1/%2', parts: '%1',
};

/** a function as the replacement, so that "$&" in a text stays as it is */
export const fill = (text, ...values) => text.replace(/%([12])/g, (m, n) => String(values[n - 1] ?? m));

// a seek this close to the end skips the rest, it is not listening to the end
const END = 0.5;

export const nearEnd = (position, duration) => duration > 0 && position >= duration - END;

let ids = 0;

const svg = (cls, box, body) => `<svg class="${cls}" viewBox="0 0 ${box} ${box}" aria-hidden="true">${body}</svg>`;
const LINE = 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"';
// rotate-ccw / rotate-cw from Lucide (lucide.dev, ISC license)
const ROTATE = {
    back: 'M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8M3 3v5h5',
    forward: 'M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8M21 3v5h-5',
};
// currentColor: a site's colours for buttons apply to the icons too
const PLAY = svg('aa-audio-icon-play', 24, '<path fill="currentColor" d="M8 5.5v13l11-6.5z"/>')
    + svg('aa-audio-icon-pause', 24, '<path fill="currentColor" d="M7 5h3.6v14H7zM13.4 5H17v14h-3.6z"/>')
    + svg('aa-audio-icon-again', 24, `<path ${LINE} d="${ROTATE.back}"/>`);
const turn = (seconds, way) => svg('aa-audio-turn', 24, `<path ${LINE} d="${ROTATE[way]}"/>`
    + `<text x="12" y="15.6" text-anchor="middle">${seconds}</text>`);
const CHEVRON = svg('aa-audio-chevron', 24, `<path ${LINE} d="M6.5 9.5 12 15l5.5-5.5"/>`);
const ALERT = svg('aa-audio-alert', 24, `<circle cx="12" cy="12" r="9.5" ${LINE}/><path ${LINE} d="M12 7v6.2"/><circle cx="12" cy="16.8" r="1.3" fill="currentColor"/>`);

const create = (parent, tag, className = '', attrs = {}, text = '') => {
    const el = document.createElement(tag);
    el.className = className;
    for (const [name, value] of Object.entries(attrs)) {
        el.setAttribute(name, value);
    }
    el.textContent = text;
    parent?.append(el);
    return el;
};

if (globalThis.customElements && !customElements.get('aa-audio')) {
    customElements.define('aa-audio', class extends HTMLElement {
        connectedCallback() {
            if (this.hasAttribute('ready')) {
                return;
            }
            const audio = this.querySelector('audio');
            const data = attempt(() => JSON.parse(this.querySelector('script[type="application/json"]').textContent));
            // no ad player yet
            const list = playlist(Array.isArray(data?.chapters) ? data.chapters : [], Math.random, false).flatMap((c) => {
                if (c.ad) {
                    return [c];
                }
                const url = resolve(c.src, document.baseURI);
                return url ? [{ ...c, url }] : [];
            });
            if (!audio || !list.some((c) => c.main)) {
                return;
            }
            this.audio = audio;
            this.texts = { ...TEXTS, ...data.texts };
            this.state = start(list, !audio.paused || audio.currentTime > 0);
            this.main = list[mainIndex(list)];
            // preload="none" loads no metadata
            this.mainDuration = Math.max(Number(this.main.duration) || 0, 0);
            this.locale = document.documentElement.lang || undefined;
            // the player shows copies of the site's nodes, never a string as HTML
            const ol = this.querySelector(':scope > template.aa-audio-cues')?.content.firstElementChild;
            this.notes = cues([...(ol?.children ?? [])].filter((li) => li.matches('li')).map((li) => ({
                at: parseFloat(li.dataset.at),
                end: parseFloat(li.dataset.end),
                title: li.querySelector('[data-part]')?.textContent.replace(/\s+/g, ' ').trim(),
                shows: shows(li),
                li,
            })));
            this.parts = partsOf(this.notes, this.duration);
            this.build();
            this.load();
            audio.removeAttribute('controls');
            this.setAttribute('ready', '');
            this.listen();
            if (!audio.paused) {
                this.onPlay();
            }
            this.paint();
            attempt(() => matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => this.paint()));
            this.render();
        }

        get chapter() {
            return this.state.list[this.state.index];
        }

        get after() {
            return this.state.done || this.state.index > mainIndex(this.state.list);
        }

        get played() {
            return this.chapter.main && !this.state.done ? this.audio.currentTime : this.after ? this.duration : 0;
        }

        build() {
            const { texts, state, parts } = this;
            const { title, mark } = this.main;
            // the mark is said once, with the player, not with every change
            const box = create(this, 'div', 'aa-audio-box', { role: 'group', 'aria-label': mark ? `${texts.player}, ${mark}` : texts.player });
            const ui = this.ui = {};
            const head = create(box, 'div', 'aa-audio-head');
            head.hidden = !title && !mark;
            ui.title = create(head, 'div', 'aa-audio-title', { title: title ?? '' }, title);
            create(head, 'span', 'aa-audio-badge', { 'aria-hidden': 'true' }, mark).hidden = !mark;
            const id = `aa-audio-${++ids}`;
            const count = parts.length;
            ui.parts = create(box, 'button', 'aa-audio-parts', { type: 'button', 'aria-expanded': 'false', 'aria-controls': id });
            create(ui.parts, 'span', 'aa-audio-count');
            create(ui.parts, 'span', 'aa-audio-part');
            ui.parts.insertAdjacentHTML('beforeend', CHEVRON);
            ui.list = create(box, 'ol', 'aa-audio-list', { id, 'aria-label': fill(texts.parts, count) });
            ui.list.hidden = true;
            // built once: a list item that holds the focus must stay
            for (const [k, p] of parts.entries()) {
                const item = create(create(ui.list, 'li'), 'button', 'aa-audio-item', { type: 'button', value: k });
                create(item, 'span', 'aa-audio-number', {}, k + 1);
                create(item, 'span', 'aa-audio-name', {}, p.title);
                create(item, 'span', 'aa-audio-length');
            }
            this.toggleAttribute('parts', count > 1);
            ui.parts.hidden = count < 2;
            const line = create(box, 'div', 'aa-audio-line');
            const main = mainIndex(state.list);
            ui.before = create(line, 'span', 'aa-audio-mark', { 'aria-hidden': 'true' });
            ui.before.hidden = !main;
            ui.rail = create(line, 'div', 'aa-audio-rail');
            ui.segments = (count > 1 ? parts : [0]).map(() => create(ui.rail, 'span', 'aa-audio-segment'));
            ui.range = create(ui.rail, 'input', 'aa-audio-range', {
                type: 'range', min: 0, max: 0, step: 1, value: 0, 'aria-label': texts.position,
            });
            ui.after = create(line, 'span', 'aa-audio-mark', { 'aria-hidden': 'true' });
            ui.after.hidden = main === state.list.length - 1;
            const deck = create(box, 'div', 'aa-audio-deck');
            const controls = create(deck, 'div', 'aa-audio-controls');
            ui.play = create(controls, 'button', 'aa-audio-play', { type: 'button' });
            ui.play.innerHTML = PLAY;
            ui.time = create(controls, 'span', 'aa-audio-time');
            for (const way of ['back', 'forward']) {
                ui[way] = create(controls, 'button', `aa-audio-${way}`, { type: 'button', 'aria-label': fill(texts[way], SKIP[way]) });
                ui[way].innerHTML = turn(SKIP[way], way);
            }
            ui.speed = create(controls, 'button', 'aa-audio-speed', { type: 'button' });
            ui.info = create(deck, 'div', 'aa-audio-info');
            ui.status = create(box, 'span', 'aa-audio-status', { role: 'status' });
            this.number = intl(Intl.NumberFormat, this.locale) ?? new Intl.NumberFormat();
            this.draw();
        }

        listen() {
            const { audio, ui } = this;
            // an action says its result, not the states it passes through
            const act = (fn, text) => {
                this.quiet = true;
                fn();
                this.quiet = false;
                this.tell(text());
            };
            // iOS lets play only in the tap
            ui.play.addEventListener('click', () => {
                // a site may have switched its colours since
                this.paint();
                // Firefox leaves an element with an error not paused
                if (this.failed) {
                    this.failed = false;
                    audio.load();
                } else if (!audio.paused) {
                    audio.pause();
                    return;
                } else if (this.sought && this.chapter.main) {
                    // paused at the end after a seek: on with the next chapter, in every browser
                    this.sought = false;
                    this.apply(steps(this.state, 'play', 'sought'));
                    if (this.state.done) {
                        // the seek before loading stays the start of the next load: Play again would end at once
                        audio.currentTime = 0;
                    }
                    return;
                }
                this.play(true);
            });
            // before Play both go to the article; +30 skips a jingle, -15 returns from an appeal
            const where = () => ui.range.getAttribute('aria-valuetext');
            ui.back.addEventListener('click', () => act(() => {
                if (this.chapter.main || this.after || !this.state.started) {
                    this.seek(this.played - SKIP.back);
                }
            }, where));
            ui.forward.addEventListener('click', () => act(() => {
                if ((this.chapter.main || !this.state.started) && !this.state.done) {
                    this.seek(this.played + SKIP.forward);
                } else if (!this.after) {
                    this.apply(step(this.state, 'skip'));
                }
            }, where));
            // a new src keeps the default rate
            ui.speed.addEventListener('click', () => act(() => {
                audio.playbackRate = audio.defaultPlaybackRate = RATES[(RATES.indexOf(audio.defaultPlaybackRate) + 1) % RATES.length];
                this.render();
            }, () => ui.speed.getAttribute('aria-label')));
            ui.parts.addEventListener('click', () => this.open(ui.list.hidden));
            // the row names the chosen part, and Escape returns there too
            ui.list.addEventListener('click', (e) => {
                const item = e.target.closest('button');
                if (item) {
                    act(() => {
                        this.seek(this.parts[item.value].at);
                        if (audio.paused) {
                            this.play(true);
                        }
                    }, () => (this.loading ? this.texts.loading : this.partName));
                    ui.parts.focus();
                }
            });
            this.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && !ui.list.hidden) {
                    this.open(false);
                    ui.parts.focus();
                }
            });
            // the info line does not change under a finger or the keyboard focus, and ignores a tap on what just came
            const { info } = ui;
            const hold = (key, on) => {
                this[key] = on;
                setTimeout(() => this.info(), 250);
            };
            info.addEventListener('pointerdown', () => {
                this.pressedAt = performance.now();
                hold('pressed', true);
            });
            for (const event of ['pointerup', 'pointercancel', 'pointerleave']) {
                info.addEventListener(event, () => hold('pressed', false));
            }
            // focus that a click or tap brings does not hold the line; a touch focuses only after the finger is up
            info.addEventListener('focusin', () => hold('focused', !(performance.now() - this.pressedAt < 1000)));
            info.addEventListener('focusout', (e) => info.contains(e.relatedTarget) || hold('focused', false));
            info.addEventListener('click', (e) => {
                if (performance.now() - this.shownAt < 450 && e.target.closest('a, button')) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                }
            }, true);
            // what does not fit is hidden, not left focusable out of sight
            new ResizeObserver(() => this.fit()).observe(info);
            ui.range.addEventListener('input', () => {
                this.dragging = true;
                this.time();
            });
            const release = () => {
                if (this.dragging) {
                    this.dragging = false;
                    const value = Number(ui.range.value);
                    // max is whole seconds, the end is past it
                    this.seek(value && value >= ui.range.max ? this.duration : value);
                }
            };
            // no change for a cancelled drag or a release outside the page
            for (const event of ['pointerup', 'pointercancel', 'blur']) {
                ui.range.addEventListener(event, release);
            }
            // VoiceOver on iOS: a change and no input
            ui.range.addEventListener('change', () => {
                this.dragging ||= Number(ui.range.value) !== Math.floor(this.played);
                release();
            });
            audio.addEventListener('play', () => this.onPlay());
            audio.addEventListener('pause', () => {
                this.busy(false);
                if (!audio.ended && this.state.playing) {
                    this.apply(step(this.state, 'pause'));
                }
            });
            audio.addEventListener('ended', () => {
                if (!this.state.playing) {
                    return;   // Firefox: a paused seek to the end
                }
                const event = this.sought ? 'sought' : 'ended';
                this.sought = false;
                this.apply(step(this.state, event));
            });
            // a broken jingle must not stop the article; a broken article waits for Play
            audio.addEventListener('error', () => {
                if (!this.chapter.main) {
                    this.apply(step(this.state, 'skip'));
                    return;
                }
                this.failed = true;
                this.busy(false);
                this.apply(step(this.state, 'pause'));
            });
            audio.addEventListener('waiting', () => this.busy(true));
            audio.addEventListener('playing', () => this.busy(false));
            audio.addEventListener('timeupdate', () => {
                // Chromium: a paused seek to the end fires no ended
                this.sought &&= audio.seeking || nearEnd(audio.currentTime, this.duration);
                this.time();
            });
            for (const event of ['durationchange', 'loadedmetadata']) {
                audio.addEventListener(event, () => {
                    this.length();
                    this.time();
                });
            }
            for (const event of ['pause', 'seeked', 'ratechange', 'durationchange']) {
                audio.addEventListener(event, () => this.position());
            }
        }

        onPlay() {
            // a double click: paused before this event came
            if (this.audio.paused) {
                return;
            }
            this.apply(step(this.state, 'play'));
            // the handlers are the chapter's; another player may have taken the session
            if (this.sessionAt !== this.state.index || navigator.mediaSession?.metadata !== this.metadata) {
                this.sessionAt = this.state.index;
                this.session();
            }
            this.position();
        }

        /** a click waits for the sound with Loading at once; a stall while playing only after 0.4 s */
        busy(on, now) {
            clearTimeout(this.timer);
            if (on && !now) {
                this.timer = setTimeout(() => this.busy(true, true), 400);
            } else if (on !== !!this.loading) {
                this.loading = on;
                this.render();
            }
        }

        /** the status says a state once, or an action's result, which says the state it leads to too */
        tell(result) {
            const { texts, state } = this;
            const text = this.failed ? texts.error : this.loading ? texts.loading : state.done ? texts.ended
                : !state.started ? '' : !state.playing ? texts.paused
                    : this.chapter.main ? this.partName ?? '' : `${texts.now}: ${this.chapter.title ?? ''}`;
            if (result || (text !== this.said && !this.dragging && !this.quiet)) {
                if (result || !this.result?.includes(text)) {
                    this.ui.status.textContent = result || text;
                }
                this.result = result;
                this.said = text;
            }
        }

        open(on) {
            this.ui.list.hidden = !on;
            this.ui.parts.setAttribute('aria-expanded', on);
        }

        seek(seconds) {
            if (!this.chapter.main || this.state.done) {
                this.apply(step(this.state, 'main'));
            }
            const at = Math.max(0, this.duration ? Math.min(seconds, this.duration) : seconds);
            this.sought = nearEnd(at, this.duration);
            this.audio.currentTime = at;
            this.time();
        }

        play(now) {
            // a first load fires no waiting
            if (this.audio.readyState < 3) {
                this.busy(true, now);
            }
            this.audio.play().catch(() => this.busy(false));
        }

        load() {
            if (this.chapter.url !== this.audio.src) {
                this.failed = false;
                this.audio.src = this.chapter.url;
                // a seek before the metadata came would carry over to the new sound
                this.audio.currentTime = 0;
            }
        }

        apply(next) {
            const changed = next.index !== this.state.index;
            this.state = next;
            if (changed) {
                this.load();
            }
            if (next.playing && (changed || this.audio.paused)) {
                this.play();
            }
            for (const { name, title, index } of next.emit) {
                this.dispatchEvent(new CustomEvent(`aa-audio:${name}`, { bubbles: true, detail: { title, index } }));
            }
            this.render();
        }

        render() {
            const { ui, texts, state } = this;
            this.toggleAttribute('playing', state.playing);
            this.toggleAttribute('extra', state.started && !this.chapter.main);
            this.toggleAttribute('ended', state.done);
            this.toggleAttribute('failed', !!this.failed);
            this.toggleAttribute('loading', !!this.loading);
            ui.play.setAttribute('aria-label', state.playing ? texts.pause : state.done ? texts.again
                : !state.started && this.duration ? `${texts.play}, ${this.total}` : texts.play);
            const rate = `${this.number.format(this.audio.defaultPlaybackRate)}×`;
            ui.speed.textContent = rate;
            ui.speed.setAttribute('aria-label', `${texts.speed}: ${rate}`);
            this.length();
            this.shown = null;
            this.time();
            this.tell();
        }

        /** Play in the page's text colour and the background behind the player */
        paint() {
            let el = this;
            let paper;
            while (el && /^(transparent|rgba\(.*,\s*0\))$/.test(paper = getComputedStyle(el).backgroundColor)) {
                el = el.parentElement;
            }
            this.style.setProperty('--_aa-audio-ink', getComputedStyle(this).color);
            this.style.setProperty('--_aa-audio-paper', el ? paper : 'Canvas');
        }

        get duration() {
            const { duration } = this.audio;
            return this.chapter.main && Number.isFinite(duration) && duration > 0 ? duration : this.mainDuration;
        }

        length() {
            const known = this.mainDuration;
            if (this.chapter.main) {
                this.mainDuration = this.duration;
            }
            this.ui.range.max = Math.floor(this.duration);
            if (known !== this.mainDuration) {
                this.draw();
            }
        }

        draw() {
            const { ui, duration } = this;
            const parts = this.parts = partsOf(this.notes, duration);
            this.total = spoken(duration, this.locale);
            const drawn = segments(parts, duration);
            ui.segments.forEach((el, k) => {
                const [from, width] = drawn[k] ?? [1, 0];
                el.style.setProperty('--aa-audio-from', from);
                el.style.setProperty('--aa-audio-width', width);
            });
            ui.list.querySelectorAll('.aa-audio-length').forEach((el, k) => {
                el.textContent = parts[k].length ? clock(parts[k].length) : '';
            });
        }

        time() {
            const { ui, duration, texts, state } = this;
            const position = this.dragging ? Number(ui.range.value) : this.played;
            this.progress(ui.rail, duration ? Math.min(1, position / duration) : 0);
            const extra = this.chapter.main || state.done || !this.audio.duration ? 0 : Math.min(1, this.audio.currentTime / this.audio.duration);
            this.progress(ui.before, this.after || this.chapter.main ? 1 : extra);
            this.progress(ui.after, state.done ? 1 : this.after ? extra : 0);
            this.parted(position);
            this.info();
            const text = `${clockAs(position, duration)} / ${duration ? clock(duration) : '-:--'}`;
            if (text === this.shown) {
                return;
            }
            this.shown = text;
            if (!this.dragging) {
                ui.range.value = Math.floor(position);
            }
            ui.time.textContent = text;
            const at = spoken(position, this.locale);
            ui.range.setAttribute('aria-valuetext', (duration ? fill(texts.of, at, this.total) : at)
                + (this.partName ? `, ${this.partName}` : ''));
        }

        /** a style write costs a recalculation */
        progress(el, value) {
            value = Math.round(value * 1000) / 1000;
            if (el.aaProgress !== value) {
                el.style.setProperty('--aa-audio-progress', el.aaProgress = value);
            }
        }

        parted(position) {
            const { parts, ui } = this;
            const index = partAt(parts, position);
            if (parts.length < 2 || index === this.partIndex) {
                return;
            }
            this.partIndex = index;
            this.partName = `${fill(this.texts.part, index + 1, parts.length)}: ${parts[index].title}`;
            const [count, title] = ui.parts.children;
            count.textContent = `${index + 1}/${parts.length}`;
            title.textContent = parts[index].title;
            ui.parts.setAttribute('aria-label', this.partName);
            ui.list.querySelectorAll('button').forEach((b, k) => (k === index ? b.setAttribute('aria-current', 'true') : b.removeAttribute('aria-current')));
            this.tell();
        }

        info() {
            const { texts, state, chapter, ui } = this;
            const cue = cueAt(this.notes, this.played);
            const key = this.failed ? 'error' : state.done ? 'ended' : this.loading ? 'loading' : !state.started ? 'label'
                : !chapter.main ? `chapter${state.index}` : this.notes[cue]?.shows ? `cue${cue}` : 'label';
            if (key === this.infoKey || this.pressed || this.focused) {
                return;
            }
            this.infoKey = key;
            const nodes = [];
            // a state is said by the status already: shown once in the accessibility tree
            const line = (cls, text, attrs) => {
                const el = create(null, 'span', cls, attrs);
                create(el, 'span', '', {}, text);
                nodes.push(el);
            };
            const message = (text, opt) => line(`aa-audio-message${opt ? ' aa-audio-opt' : ''}`, text, { 'aria-hidden': 'true' });
            const link = (c) => c?.href && c.button && nodes.push(create(null, 'a', 'aa-audio-link', { href: c.href }, c.button));
            if (key === 'error') {
                message(texts.error);
                nodes[0].insertAdjacentHTML('afterbegin', ALERT);
            } else if (key === 'ended') {
                link(state.list.findLast((c) => c.href && c.button));
                message(texts.ended, true);
            } else if (key === 'loading') {
                message(texts.loading);
            } else if (key.startsWith('chapter')) {
                if (!this.after) {
                    const skip = create(null, 'button', 'aa-audio-skip', { type: 'button' }, texts.skip);
                    skip.addEventListener('click', () => {
                        this.focused = false;
                        ui.play.focus();
                        this.apply(step(this.state, 'skip'));
                    });
                    nodes.push(skip);
                }
                link(chapter);
                line('aa-audio-message aa-audio-opt', chapter.title ?? '');
            } else if (key !== 'label') {
                nodes.push(...this.content(this.notes[cue].li));
            } else if (this.main.label) {
                line('aa-audio-label', this.main.label);
            }
            const focused = ui.info.contains(document.activeElement);
            ui.info.replaceChildren(...nodes);
            if (focused) {
                ui.play.focus();
            }
            this.shownAt = performance.now();
            this.fit();
        }

        content(li) {
            const copy = document.importNode(li, true);
            // a script of a note would run each time the note is shown
            copy.querySelectorAll('[data-part], script').forEach((b) => b.remove());
            const nodes = [...copy.childNodes].filter((n) => n.nodeType === 1 || n.textContent.trim());
            if (nodes.some((n) => n.nodeType !== 1 || !n.matches('a, button'))) {
                const text = create(null, 'span', 'aa-audio-text');
                create(text, 'span').append(...copy.childNodes);
                return [text];
            }
            return nodes;
        }

        fit() {
            const items = [...this.ui.info.children];
            const hide = (which) => items.forEach((item) => {
                item.hidden = which(item);
            });
            const wrapped = (item) => item.offsetTop > items[0].offsetTop + 4;
            hide(() => false);
            if (items.some(wrapped)) {
                hide((item) => item.matches('.aa-audio-opt'));
            }
            hide((item) => item.hidden || wrapped(item));
        }

        position() {
            const { audio, duration } = this;
            if (this.chapter.main && duration) {
                attempt(() => navigator.mediaSession.setPositionState({
                    duration, playbackRate: audio.playbackRate, position: Math.min(audio.currentTime, duration),
                }));
            }
        }

        /** Media Session is not Baseline */
        session() {
            const session = navigator.mediaSession;
            if (!session) {
                return;
            }
            const { chapter, main } = this;
            if (globalThis.MediaMetadata) {
                const image = resolve(main.image, document.baseURI);
                this.metadata = session.metadata = new MediaMetadata({
                    title: chapter.title ?? '', artist: chapter.label ?? '', album: document.title, artwork: image ? [{ src: image }] : [],
                });
            }
            const handle = (action, handler) => attempt(() => session.setActionHandler(action, handler));
            const seeks = (handler) => (chapter.main ? handler : null);
            // the parts are the tracks; a jingle is skipped as a whole
            const tracks = (way) => seeks(this.parts.length > 1 ? () => this.seek(jump(this.parts, this.played, way)) : null);
            handle('play', () => this.play());
            handle('pause', () => this.audio.pause());
            handle('seekto', seeks((d) => this.seek(d.seekTime)));
            handle('seekbackward', seeks((d) => this.seek(this.played - (d.seekOffset || SKIP.back))));
            handle('seekforward', seeks((d) => this.seek(this.played + (d.seekOffset || SKIP.forward))));
            handle('previoustrack', tracks(-1));
            handle('nexttrack', chapter.main ? tracks(1) : () => this.apply(step(this.state, 'skip')));
            if (!chapter.main) {
                attempt(() => session.setPositionState());   // not the main chapter's length
            }
        }
    });
}
