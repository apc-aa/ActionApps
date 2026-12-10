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

/** events: play, pause, ended, sought (a seek to the end), skip, main; emit = events to send */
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
            return chapter.main ? s : { ...s, index: mainIndex(s.list), adAt: -1 };
        default:
            return s;
    }
};

export const resolve = (src, base) => {
    if (typeof src !== 'string' || src === '') {
        return null;
    }
    try {
        return new URL(src, base).href;
    } catch {
        return null;
    }
};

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

export const spoken = (seconds, lang) => {
    const all = whole(seconds);
    try {
        const parts = [['hour', Math.floor(all / 3600)], ['minute', Math.floor(all / 60) % 60], ['second', all % 60]]
            .filter(([unit, n]) => n || (!all && unit === 'second'))
            .map(([unit, n]) => new Intl.NumberFormat(lang, { style: 'unit', unit, unitDisplay: 'long' }).format(n));
        return new Intl.ListFormat(lang, { type: 'unit', style: 'long' }).format(parts);
    } catch {
        return clock(all);
    }
};

export const cues = (items) => items.filter((c) => Number.isFinite(c.at) && c.at >= 0).sort((a, b) => a.at - b.at);

export const cueAt = (list, t) => {
    let found = -1;
    list.forEach((c, i) => {
        const end = Number.isFinite(c.end) ? c.end : (list[i + 1]?.at ?? Infinity);
        if (t >= c.at && t < end) {
            found = i;
        }
    });
    return found;
};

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

const RATES = [1, 1.25, 1.5, 2];

// as Chapters::BACK and FORWARD, which name the buttons
export const SKIP = { back: 15, forward: 30 };

const TEXTS = {
    ...Object.fromEntries(['player', 'play', 'pause', 'skip', 'speed', 'position', 'back', 'forward', 'again', 'loading', 'error', 'ended', 'now', 'paused']
        .map((key) => [key, key])),
    of: '%1 / %2', part: '%1/%2', parts: '%1',
};

const fill = (text, ...values) => values.reduce((out, v, i) => out.replace(`%${i + 1}`, v), text);

// a seek this close to the end skips the rest, it is not listening to the end
const END = 0.5;

export const nearEnd = (position, duration) => duration > 0 && position >= duration - END;

let sessionOwner = null;
let ids = 0;

const svg = (cls, box, body) => `<svg class="${cls}" viewBox="0 0 ${box} ${box}" aria-hidden="true" focusable="false">${body}</svg>`;
const LINE = 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"';
// currentColor: a site's colours for buttons apply to the icons too
const PLAY = svg('aa-audio-icon-play', 24, '<path fill="currentColor" d="M8 5.5v13l11-6.5z"/>')
    + svg('aa-audio-icon-pause', 24, '<path fill="currentColor" d="M7 5h3.6v14H7zM13.4 5H17v14h-3.6z"/>')
    + svg('aa-audio-icon-again', 24, `<path ${LINE} stroke-width="2.2" d="M12 5a7 7 0 1 1-6.6 4.7M4.2 4.5v5.6h5.6"/>`);
const turn = (seconds, mirror) => svg('aa-audio-turn', 32, `<g${mirror ? ' transform="matrix(-1 0 0 1 32 0)"' : ''}>`
    + `<path ${LINE} d="M9.5 9.2A10 10 0 1 1 6 16.5M9.8 4.2v5.4H4.4"/></g>`
    + `<text x="${mirror ? 15.5 : 16.5}" y="20.4" text-anchor="middle">${seconds}</text>`);
const CHEVRON = svg('aa-audio-chevron', 24, `<path ${LINE} d="M6.5 9.5 12 15l5.5-5.5"/>`);
const ALERT = svg('aa-audio-alert', 24, `<circle cx="12" cy="12" r="9.5" ${LINE}/><path ${LINE} d="M12 7v6.2"/><circle cx="12" cy="16.8" r="1.3" fill="currentColor"/>`);

const create = (parent, tag, className = '', attrs = {}, text = '') => {
    const el = document.createElement(tag);
    el.className = className;
    for (const [name, value] of Object.entries(attrs)) {
        el.setAttribute(name, value);
    }
    if (text) {
        el.textContent = text;
    }
    parent?.append(el);
    return el;
};

const transparent = (color) => !color || color === 'transparent' || /^rgba\(.*,\s*0\)$/.test(color);

if (globalThis.customElements && !customElements.get('aa-audio')) {
    customElements.define('aa-audio', class extends HTMLElement {
        connectedCallback() {
            if (this.hasAttribute('ready')) {
                return;
            }
            const audio = this.querySelector('audio');
            let data;
            try {
                data = JSON.parse(this.querySelector('script[type="application/json"]')?.textContent ?? '');
            } catch {
                return;
            }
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
            this.mainDuration = Number(this.main.duration) > 0 ? Number(this.main.duration) : 0;
            this.locale = document.documentElement.lang || undefined;
            // the player shows copies of the site's nodes, never a string as HTML
            this.notes = cues([...this.querySelectorAll(':scope > ol.aa-audio-cues > li')].map((li) => ({
                at: parseFloat(li.dataset.at),
                end: parseFloat(li.dataset.end),
                title: li.querySelector('[data-part]')?.textContent.replace(/\s+/g, ' ').trim(),
                li,
            })));
            this.notes.forEach((n, i) => {
                n.shows = this.content(i).length > 0;
            });
            this.build();
            this.load();
            audio.removeAttribute('controls');
            this.setAttribute('ready', '');
            this.listen();
            if (!audio.paused) {
                this.onPlay();
            }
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

        get parts() {
            return partsOf(this.notes, this.duration);
        }

        build() {
            const { texts, state } = this;
            const box = create(this, 'div', 'aa-audio-box', { role: 'group', 'aria-label': texts.player });
            const ui = this.ui = {};
            ui.title = create(box, 'div', 'aa-audio-title', { title: this.main.title ?? '' }, this.main.title);
            ui.title.hidden = !this.main.title;
            const id = `aa-audio-${++ids}`;
            const count = this.parts.length;
            ui.parts = create(box, 'button', 'aa-audio-parts', { type: 'button', 'aria-expanded': 'false', 'aria-controls': id });
            create(ui.parts, 'span', 'aa-audio-count');
            create(ui.parts, 'span', 'aa-audio-part');
            ui.parts.insertAdjacentHTML('beforeend', CHEVRON);
            ui.list = create(box, 'ol', 'aa-audio-list', { id, 'aria-label': fill(texts.parts, count) });
            ui.list.hidden = true;
            this.toggleAttribute('parts', count > 1);
            ui.parts.hidden = count < 2;
            const line = create(box, 'div', 'aa-audio-line');
            const main = mainIndex(state.list);
            ui.before = create(line, 'span', 'aa-audio-mark', { 'aria-hidden': 'true' });
            ui.before.hidden = !main;
            ui.rail = create(line, 'div', 'aa-audio-rail');
            ui.segments = (count > 1 ? this.parts : [0]).map(() => create(ui.rail, 'span', 'aa-audio-segment'));
            ui.range = create(ui.rail, 'input', 'aa-audio-range', {
                type: 'range', min: '0', max: '0', step: '1', value: '0', 'aria-label': texts.position,
            });
            ui.after = create(line, 'span', 'aa-audio-mark', { 'aria-hidden': 'true' });
            ui.after.hidden = main === state.list.length - 1;
            const deck = create(box, 'div', 'aa-audio-deck');
            const controls = create(deck, 'div', 'aa-audio-controls');
            ui.play = create(controls, 'button', 'aa-audio-play', { type: 'button' });
            ui.play.innerHTML = PLAY;
            ui.time = create(controls, 'span', 'aa-audio-time');
            for (const way of ['back', 'forward']) {
                ui[way] = create(controls, 'button', `aa-audio-${way}`, { type: 'button', 'aria-label': texts[way] });
                ui[way].innerHTML = turn(SKIP[way], way === 'forward');
            }
            ui.speed = create(controls, 'button', 'aa-audio-speed', { type: 'button' });
            ui.info = create(deck, 'div', 'aa-audio-info');
            // never the running time
            ui.status = create(box, 'span', 'aa-audio-status', { role: 'status' });
            try {
                this.number = new Intl.NumberFormat(this.locale);
            } catch {
                this.number = new Intl.NumberFormat();
            }
            this.partIndex = -1;
            this.draw();
        }

        listen() {
            const { audio, ui } = this;
            // iOS lets play only in the tap
            ui.play.addEventListener('click', () => {
                // Firefox leaves an element with an error not paused
                if (this.failed) {
                    this.failed = false;
                    this.announce('');
                    audio.load();
                } else if (!audio.paused) {
                    audio.pause();
                    return;
                } else if (this.sought && this.chapter.main) {
                    // paused at the end after a seek: on with the next chapter, in every browser
                    this.sought = false;
                    this.apply(step(step(this.state, 'play'), 'sought'));
                    return;
                }
                this.play();
            });
            // before Play both go to the article; +30 skips a jingle, -15 returns from an appeal
            ui.back.addEventListener('click', () => {
                if (this.chapter.main || this.after || !this.state.started) {
                    this.seek(this.played - SKIP.back);
                }
            });
            ui.forward.addEventListener('click', () => {
                if ((this.chapter.main || !this.state.started) && !this.state.done) {
                    this.seek(this.played + SKIP.forward);
                } else if (!this.after) {
                    this.apply(step(this.state, 'skip'));
                }
            });
            // a new src keeps the default rate
            ui.speed.addEventListener('click', () => {
                audio.playbackRate = audio.defaultPlaybackRate = RATES[(RATES.indexOf(audio.defaultPlaybackRate) + 1) % RATES.length];
                this.render();
            });
            ui.parts.addEventListener('click', () => this.open(ui.list.hidden));
            ui.list.addEventListener('click', (e) => {
                const item = e.target.closest('button');
                if (item) {
                    this.seek(this.parts[item.value].at);
                    if (audio.paused) {
                        this.play();
                    }
                }
            });
            this.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && !ui.list.hidden) {
                    this.open(false);
                    ui.parts.focus();
                }
            });
            this.guard();
            ui.range.addEventListener('input', () => {
                this.dragging = true;
                this.time();
            });
            const release = () => {
                if (this.dragging) {
                    this.dragging = false;
                    this.seek(Number(ui.range.value));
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
                if (!audio.ended && this.state.playing) {
                    this.apply(step(this.state, 'pause'));
                    this.announce(this.failed ? this.texts.error : this.texts.paused);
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
                this.announce(this.texts.error);
                this.apply(step(this.state, 'pause'));
            });
            audio.addEventListener('waiting', () => this.busy(true));
            for (const event of ['playing', 'pause', 'emptied']) {
                audio.addEventListener(event, () => this.busy(false));
            }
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

        /** the info line does not change under a finger or the keyboard focus, and ignores a tap on what just came */
        guard() {
            const { info } = this.ui;
            const hold = (key, on) => {
                this[key] = on;
                setTimeout(() => this.info(), 250);
            };
            info.addEventListener('pointerdown', () => hold('pressed', true));
            for (const event of ['pointerup', 'pointercancel', 'pointerleave']) {
                info.addEventListener(event, () => hold('pressed', false));
            }
            // a clicked link keeps the focus, but only a keyboard user reads the line there
            info.addEventListener('focusin', (e) => hold('focused', e.target.matches(':focus-visible')));
            info.addEventListener('focusout', (e) => info.contains(e.relatedTarget) || hold('focused', false));
            info.addEventListener('click', (e) => {
                if (performance.now() - this.shownAt < 450 && e.target.closest('a, button')) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                }
            }, true);
            // what does not fit is hidden, not left focusable out of sight
            new ResizeObserver(() => this.fit()).observe(info);
        }

        onPlay() {
            this.apply(step(this.state, 'play'));
            if (sessionOwner !== this || this.sessionIndex !== this.state.index) {
                this.session();
            }
            this.position();
        }

        busy(on) {
            clearTimeout(this.timer);
            if (on) {
                this.timer = setTimeout(() => {
                    this.loading = true;
                    this.announce(this.texts.loading);
                    this.render();
                }, 400);
            } else if (this.loading) {
                this.loading = false;
                if (this.ui.status.textContent === this.texts.loading) {
                    this.announce('');
                }
                this.render();
            }
        }

        announce(text) {
            this.ui.status.textContent = text;
        }

        open(on) {
            this.ui.list.hidden = !on;
            this.ui.parts.setAttribute('aria-expanded', String(on));
        }

        seek(seconds) {
            if (!this.chapter.main || this.state.done) {
                this.apply({ ...step(this.state, 'main'), done: false });
            }
            const at = Math.max(0, this.duration ? Math.min(seconds, this.duration) : seconds);
            this.sought = nearEnd(at, this.duration);
            this.audio.currentTime = at;
            this.time();
        }

        play() {
            // a first load fires no waiting
            if (this.audio.readyState < 3) {
                this.busy(true);
            }
            this.audio.play().catch(() => this.busy(false));
        }

        load() {
            if (this.chapter.url !== this.audio.src) {
                this.failed = false;
                this.audio.src = this.chapter.url;
            }
        }

        apply(next) {
            const previous = this.state;
            this.state = next;
            const changed = next.index !== previous.index;
            if (changed) {
                this.load();
            }
            if (next.playing && (changed || this.audio.paused)) {
                this.play();
            }
            this.toggleAttribute('playing', next.playing);
            if (next.done !== previous.done) {
                this.announce(next.done ? this.texts.ended : '');
            } else if ((changed || !previous.started) && next.started) {
                this.announce(this.chapter.main ? '' : `${this.texts.now}: ${this.chapter.title ?? ''}`);
            } else if (next.playing && !previous.playing && this.ui.status.textContent === this.texts.paused) {
                this.announce('');
            }
            if (changed) {
                this.partIndex = -1;
            }
            for (const { name, title, index } of next.emit) {
                this.dispatchEvent(new CustomEvent(`aa-audio:${name}`, { bubbles: true, detail: { title, index } }));
            }
            this.render();
        }

        render() {
            const { ui, texts, state } = this;
            const focused = this.contains(document.activeElement) ? document.activeElement : null;
            this.toggleAttribute('extra', state.started && !this.chapter.main);
            this.toggleAttribute('ended', state.done);
            this.toggleAttribute('failed', !!this.failed);
            this.toggleAttribute('loading', !!this.loading);
            this.paint();
            let name = texts.play;
            if (state.playing) {
                name = texts.pause;
            } else if (state.done) {
                name = texts.again;
            } else if (!state.started && this.duration) {
                name = `${texts.play}, ${spoken(this.duration, this.locale)}`;
            }
            ui.play.setAttribute('aria-label', name);
            const rate = `${this.number.format(this.audio.defaultPlaybackRate)}×`;
            ui.speed.textContent = rate;
            ui.speed.setAttribute('aria-label', `${texts.speed}: ${rate}`);
            this.length();
            this.shown = null;
            this.time();
            if (focused && !focused.isConnected) {
                ui.play.focus();
            }
        }

        /** Play in the colours of the page: its text and the background behind the player */
        paint() {
            let el = this;
            let paper;
            while (el && transparent(paper = getComputedStyle(el).backgroundColor)) {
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
            this.ui.range.max = String(Math.floor(this.duration));
            if (known !== this.mainDuration) {
                this.draw();
            }
        }

        draw() {
            const { ui, parts, duration } = this;
            const drawn = segments(parts, duration);
            ui.segments.forEach((el, k) => {
                const [from, width] = drawn[k] ?? [1, 0];
                el.style.setProperty('--aa-audio-from', String(from));
                el.style.setProperty('--aa-audio-width', String(width));
            });
            if (parts.length > 1) {
                ui.list.replaceChildren(...parts.map((p, k) => {
                    const li = create(null, 'li', '');
                    const item = create(li, 'button', 'aa-audio-item', { type: 'button', value: String(k) });
                    create(item, 'span', 'aa-audio-number', {}, String(k + 1));
                    create(item, 'span', 'aa-audio-name', {}, p.title);
                    create(item, 'span', 'aa-audio-length', {}, p.length ? clock(p.length) : '');
                    return li;
                }));
                this.current();
            }
        }

        current() {
            [...this.ui.list.querySelectorAll('button')].forEach((b, k) => (k === this.partIndex ? b.setAttribute('aria-current', 'true') : b.removeAttribute('aria-current')));
        }

        time() {
            const { ui, duration, texts, state } = this;
            const position = this.dragging ? Number(ui.range.value) : this.played;
            const progress = duration ? Math.min(1, position / duration) : 0;
            ui.rail.style.setProperty('--aa-audio-progress', String(progress));
            const extra = this.chapter.main || state.done || !this.audio.duration ? 0 : Math.min(1, this.audio.currentTime / this.audio.duration);
            ui.before.style.setProperty('--aa-audio-progress', String(this.after || this.chapter.main ? 1 : extra));
            ui.after.style.setProperty('--aa-audio-progress', String(state.done ? 1 : this.after ? extra : 0));
            this.parted(position);
            this.info();
            const text = `${clockAs(position, duration)} / ${duration ? clock(duration) : '-:--'}`;
            if (text === this.shown) {
                return;
            }
            this.shown = text;
            if (!this.dragging) {
                ui.range.value = String(Math.floor(position));
            }
            ui.time.textContent = text;
            const at = spoken(position, this.locale);
            ui.range.setAttribute('aria-valuetext', (duration ? fill(texts.of, at, spoken(duration, this.locale)) : at) + (this.partName ?? ''));
        }

        parted(position) {
            const { parts, ui, texts } = this;
            if (parts.length < 2) {
                return;
            }
            const index = partAt(parts, position);
            if (index === this.partIndex) {
                return;
            }
            const name = `${fill(texts.part, index + 1, parts.length)}: ${parts[index].title}`;
            if (this.chapter.main && !this.state.done && this.state.playing && !this.dragging) {
                this.announce(name);
            }
            this.partIndex = index;
            this.partName = `, ${name}`;
            const [count, title] = ui.parts.children;
            count.textContent = `${index + 1}/${parts.length}`;
            title.textContent = parts[index].title;
            ui.parts.setAttribute('aria-label', name);
            this.current();
        }

        info() {
            const { texts, state, chapter } = this;
            const cue = cueAt(this.notes, this.played);
            let key = 'label';
            if (this.failed) {
                key = 'error';
            } else if (state.done) {
                key = 'ended';
            } else if (this.loading) {
                key = 'loading';
            } else if (!state.started) {
                key = 'label';
            } else if (!chapter.main) {
                key = `chapter${state.index}`;
            } else if (this.notes[cue]?.shows) {
                key = `cue${cue}`;
            }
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
                if (this.after) {
                    link(chapter);
                } else {
                    nodes.push(create(null, 'button', 'aa-audio-skip', { type: 'button' }, texts.skip));
                    nodes[0].addEventListener('click', () => {
                        this.focused = false;
                        this.ui.play.focus();
                        this.apply(step(this.state, 'skip'));
                    });
                }
                line('aa-audio-message aa-audio-opt', chapter.title ?? '');
            } else if (key !== 'label') {
                nodes.push(...this.content(cue));
            } else if (this.main.label) {
                line('aa-audio-label', this.main.label);
            }
            const focused = this.ui.info.contains(document.activeElement);
            this.ui.info.replaceChildren(...nodes);
            if (focused) {
                this.ui.play.focus();
            }
            this.shownAt = performance.now();
            this.fit();
        }

        content(index) {
            const li = this.notes[index].li.cloneNode(true);
            li.querySelectorAll('[data-part]').forEach((b) => b.remove());
            const nodes = [...li.childNodes].filter((n) => n.nodeType === 1 || n.textContent.trim());
            if (nodes.some((n) => n.nodeType !== 1 || !n.matches('a, button'))) {
                const text = create(null, 'span', 'aa-audio-text');
                create(text, 'span').append(...li.childNodes);
                return [text];
            }
            return nodes;
        }

        fit() {
            const items = [...this.ui.info.children];
            items.forEach((item) => {
                item.hidden = false;
            });
            const top = items[0]?.offsetTop;
            const wrapped = () => items.filter((item) => !item.hidden && item.offsetTop > top + 4);
            if (wrapped().length) {
                items.filter((item) => item.matches('.aa-audio-opt')).forEach((item) => {
                    item.hidden = true;
                });
            }
            wrapped().forEach((item) => {
                item.hidden = true;
            });
        }

        position() {
            const { audio, duration } = this;
            if (!this.chapter.main || !duration || !navigator.mediaSession?.setPositionState) {
                return;
            }
            try {
                navigator.mediaSession.setPositionState({
                    duration, playbackRate: audio.playbackRate, position: Math.min(audio.currentTime, duration),
                });
            } catch {
                // refused: no position shown
            }
        }

        /** Media Session is not Baseline */
        session() {
            const session = navigator.mediaSession;
            if (!session) {
                return;
            }
            const { chapter, main } = this;
            sessionOwner = this;
            this.sessionIndex = this.state.index;
            if (globalThis.MediaMetadata) {
                const image = resolve(main.image, document.baseURI);
                session.metadata = new MediaMetadata({
                    title: chapter.title ?? '', artist: chapter.label ?? '', album: document.title, artwork: image ? [{ src: image }] : [],
                });
            }
            const handle = (action, handler) => {
                try {
                    session.setActionHandler(action, handler);
                } catch {
                    // an action unknown to the browser
                }
            };
            const seeks = (handler) => (chapter.main ? handler : null);
            handle('play', () => this.play());
            handle('pause', () => this.audio.pause());
            handle('seekto', seeks((d) => this.seek(d.seekTime)));
            handle('seekbackward', seeks((d) => this.seek(this.played - (d.seekOffset || SKIP.back))));
            handle('seekforward', seeks((d) => this.seek(this.played + (d.seekOffset || SKIP.forward))));
            handle('nexttrack', chapter.main ? null : () => this.apply(step(this.state, 'skip')));
            if (!chapter.main) {
                try {
                    session.setPositionState();   // not the main chapter's length
                } catch {
                    // no position state
                }
            }
        }
    });
}
