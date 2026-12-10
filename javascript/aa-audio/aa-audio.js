/**
 * <aa-audio> - chapters (jingle, article, appeal) on one <audio>; markup and keys: AA\Audio\Chapters ({audio}).
 *   <aa-audio><script type="application/json">{"chapters":[…],"texts":{…}}</script>
 *   <audio controls preload="none" src="<main chapter>"></audio></aa-audio>
 * Without the script the native <audio> plays the main chapter.
 * Events (bubbling, detail {title, index}): aa-audio:play (first start), aa-audio:ad, aa-audio:complete.
 * State attributes: ready, playing, loading, extra (not the main chapter), ended, failed; look: aa-audio.css.
 * Pure functions are exported for node --test.
 */

/** Chapters to play: one of each pick group (chosen once per page view), adverts only with an ad source */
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

/** The first state; at the main chapter when the fallback <audio> already plays */
export const start = (list, mainPlaying = false) => ({
    list, index: mainPlaying ? mainIndex(list) : 0, playing: false, started: false, completed: false, done: false, adAt: -1, emit: [],
});

/** The next chapter; after the last one the player stops at the main one */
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

/** The state after an event: play, pause, ended, sought (ended by a seek to the end), skip, main (a seek before
 *  Play goes to the main chapter); state.emit lists the events to send. */
export const step = (state, event) => {
    const s = { ...state, emit: [] };
    const chapter = s.list[s.index] ?? {};
    switch (event) {
        case 'play':
            if (!s.started) {
                s.emit.push(note('play', s.list, s.index));
            }
            // an advert reached while paused starts with Play; a resumed one is the same advert
            if (chapter.ad && s.adAt !== s.index) {
                s.emit.push(note('ad', s.list, s.index));
                s.adAt = s.index;
            }
            return { ...s, playing: true, started: true, done: false };
        case 'pause':
            return { ...s, playing: false };
        case 'ended':
            if (chapter.main && s.playing && !s.completed) {
                s.emit.push(note('complete', s.list, s.index));
                s.completed = true;
            }
            return advance(s);
        case 'sought':
            return advance(s);
        case 'skip':
            return chapter.main ? s : advance(s);
        case 'main':
            return chapter.main ? s : { ...s, index: mainIndex(s.list), adAt: -1 };
        default:
            return s;
    }
};

/** Absolute UTF-8 encoded address, or null for one the browser can not parse */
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

/** m:ss, or h:mm:ss from an hour; 0:00 for a duration not known yet */
export const clock = (seconds) => {
    const all = whole(seconds);
    const h = Math.floor(all / 3600);
    const m = Math.floor((all % 3600) / 60);
    const ss = String(all % 60).padStart(2, '0');
    return h ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`;
};

/** "3 minutes, 20 seconds" in the given language; clock() for an invalid language tag */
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

const RATES = [1, 1.25, 1.5, 2];

// as Chapters::BACK and FORWARD, which name the buttons
export const SKIP = { back: 15, forward: 30 };

// texts come from {audio}; hand-written markup without them shows the keys
const TEXTS = {
    ...Object.fromEntries(['player', 'play', 'pause', 'skip', 'speed', 'position', 'back', 'forward', 'again', 'loading', 'error', 'ended', 'now']
        .map((key) => [key, key])),
    of: '%1 / %2',
};

// a seek this close to the end (s) skips the rest; it is not listening to the end
const END = 0.5;

export const nearEnd = (position, duration) => duration > 0 && position >= duration - END;

// the player the lock screen shows - a page may have more
let sessionOwner = null;

// the sign is cut out of the disc (shaped by CSS): the page shows through, so it contrasts on any page
const disc = (cls, sign) => `<svg class="aa-audio-icon-${cls}" viewBox="0 0 48 48" aria-hidden="true" focusable="false">`
    + `<path class="aa-audio-disc" fill-rule="evenodd" d="M0 0h48v48H0Z${sign}"/><path class="aa-audio-sign" d="${sign}"/></svg>`;
const PLAY = disc('play', 'M19 14v20l15-10Z') + disc('pause', 'M16 14h6v20h-6ZM26 14h6v20h-6Z');
const turn = (mirror) => `<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path${mirror ? ' transform="matrix(-1 0 0 1 24 0)"' : ''}`
    + ' fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"'
    + ' d="M12 3a9 9 0 1 1-9 9M14.5.5 11.5 3l3 2.5"/></svg>';

const create = (parent, tag, className, attrs = {}) => {
    const el = document.createElement(tag);
    el.className = className;
    for (const [name, value] of Object.entries(attrs)) {
        el.setAttribute(name, value);
    }
    parent.append(el);
    return el;
};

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
                return;   // the native <audio> stays
            }
            // no ad player yet, so adverts are left out; so is a sound without a usable address
            const list = playlist(Array.isArray(data?.chapters) ? data.chapters : [], Math.random, false).flatMap((c) => {
                if (c.ad) {
                    return [c];
                }
                const url = resolve(c.src, document.baseURI);
                return url ? [{ ...c, url }] : [];
            });
            // {audio} writes no player without the main sound, hand-written markup may
            if (!audio || !list.some((c) => c.main)) {
                return;
            }
            this.audio = audio;
            this.texts = { ...TEXTS, ...data.texts };
            this.state = start(list, !audio.paused || audio.currentTime > 0);
            this.main = list[mainIndex(list)];
            // preload="none" loads no metadata: the page tells the length
            this.mainDuration = Number(this.main.duration) > 0 ? Number(this.main.duration) : 0;
            this.lang = document.documentElement.lang || undefined;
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

        /** the bar (skips, slider, time) shows the main chapter, before the first Play too */
        get bar() {
            return !!this.chapter.main || !this.state.started;
        }

        /** position in the main chapter */
        get played() {
            return this.chapter.main ? this.audio.currentTime : 0;
        }

        build() {
            const { texts } = this;
            const box = create(this, 'div', 'aa-audio-box', { role: 'group', 'aria-label': texts.player });
            const ui = this.ui = {};
            ui.head = create(box, 'div', 'aa-audio-head');
            ui.title = create(ui.head, 'span', 'aa-audio-title');
            ui.label = create(ui.head, 'span', 'aa-audio-label');
            ui.play = create(box, 'button', 'aa-audio-play', { type: 'button' });
            ui.play.innerHTML = PLAY;
            ui.note = create(box, 'div', 'aa-audio-note');
            ui.now = create(ui.note, 'span', 'aa-audio-now');
            create(ui.now, 'span', 'aa-audio-now-label').textContent = texts.now;
            ui.chapter = create(ui.now, 'span', 'aa-audio-chapter');
            ui.message = create(ui.note, 'span', 'aa-audio-message');
            ui.link = create(ui.note, 'a', 'aa-audio-link');
            ui.skip = create(box, 'button', 'aa-audio-skip', { type: 'button' });
            ui.skip.textContent = texts.skip;
            for (const way of ['back', 'forward']) {
                const button = ui[way] = create(box, 'button', `aa-audio-${way}`, { type: 'button', 'aria-label': texts[way] });
                button.innerHTML = turn(way === 'forward');
                create(button, 'span', 'aa-audio-seconds').textContent = String(SKIP[way]);
            }
            ui.range = create(box, 'input', 'aa-audio-range', {
                type: 'range', min: '0', max: '0', step: '1', value: '0', 'aria-label': texts.position,
            });
            ui.time = create(box, 'span', 'aa-audio-time');
            ui.speed = create(box, 'button', 'aa-audio-speed', { type: 'button' });
            // the one live region: loading, chapter, error, end - never the running time
            ui.status = create(box, 'span', 'aa-audio-status', { role: 'status' });
            try {
                this.number = new Intl.NumberFormat(this.lang);
            } catch {
                this.number = new Intl.NumberFormat();   // the lang attribute is not a valid language tag
            }
        }

        listen() {
            const { audio, ui } = this;
            // play() right in the click: iOS lets play only an element started by a tap
            ui.play.addEventListener('click', () => {
                // first: Firefox leaves an element with an error not paused
                if (this.failed) {
                    this.failed = false;
                    this.announce('');
                    audio.load();   // an element with an error plays again only after a new load
                } else if (!audio.paused) {
                    audio.pause();
                    return;
                }
                this.play();
            });
            ui.skip.addEventListener('click', () => this.apply(step(this.state, 'skip')));
            ui.back.addEventListener('click', () => this.seek(this.played - SKIP.back));
            ui.forward.addEventListener('click', () => this.seek(this.played + SKIP.forward));
            // a new src keeps the default rate, so the speed applies to every chapter
            ui.speed.addEventListener('click', () => {
                audio.playbackRate = audio.defaultPlaybackRate = RATES[(RATES.indexOf(audio.defaultPlaybackRate) + 1) % RATES.length];
                this.render();
            });
            // a drag moves the shown time; the sound seeks once, when the range is let go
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
            // no change comes for a cancelled drag or a release outside the page
            for (const event of ['pointerup', 'pointercancel', 'blur']) {
                ui.range.addEventListener(event, release);
            }
            // VoiceOver on iOS may set the value with a change and no input
            ui.range.addEventListener('change', () => {
                this.dragging ||= Number(ui.range.value) !== Math.floor(this.played);
                release();
            });
            audio.addEventListener('play', () => this.onPlay());
            // the browser pauses at the end of a chapter; the player plays on with the next one
            audio.addEventListener('pause', () => audio.ended || this.apply(step(this.state, 'pause')));
            audio.addEventListener('ended', () => {
                const event = this.sought ? 'sought' : 'ended';
                this.sought = false;
                this.apply(step(this.state, event));
            });
            // a broken jingle or appeal must not stop the article; a broken article waits for Play to retry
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
            // a short wait for data is not worth a word
            audio.addEventListener('waiting', () => this.busy(true));
            for (const event of ['playing', 'pause', 'emptied']) {
                audio.addEventListener(event, () => this.busy(false));
            }
            audio.addEventListener('timeupdate', () => {
                // a paused seek to the end may fire no ended; a play then starts over and its end is a real one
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
            this.apply(step(this.state, 'play'));
            if (sessionOwner !== this || this.sessionIndex !== this.state.index) {
                this.session();
            }
            this.position();
        }

        /** loading: shown and said only when the wait is noticeable */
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

        /** a seek to the end skips the rest, it does not complete the chapter */
        seek(seconds) {
            if (!this.chapter.main) {
                this.apply(step(this.state, 'main'));
            }
            const at = Math.max(0, this.duration ? Math.min(seconds, this.duration) : seconds);
            this.sought = nearEnd(at, this.duration);
            this.audio.currentTime = at;
            this.time();
        }

        play() {
            // a broken file: the error event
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
            } else if (changed && next.started) {
                this.announce(`${this.texts.now}: ${this.chapter.title ?? ''}`);
            }
            for (const { name, title, index } of next.emit) {
                this.dispatchEvent(new CustomEvent(`aa-audio:${name}`, { bubbles: true, detail: { title, index } }));
            }
            this.render();
        }

        render() {
            const { ui, texts, chapter, state, main } = this;
            const focused = this.contains(document.activeElement) ? document.activeElement : null;
            const extra = !this.bar;
            this.toggleAttribute('extra', extra);
            this.toggleAttribute('ended', state.done);
            this.toggleAttribute('failed', !!this.failed);
            this.toggleAttribute('loading', !!this.loading);
            // the article's title and label stay while other chapters play
            ui.title.textContent = main.title ?? '';
            ui.label.textContent = main.label ?? '';
            ui.label.hidden = !main.label;
            let name = texts.play;
            if (state.playing) {
                name = texts.pause;
            } else if (state.done) {
                name = texts.again;
            } else if (!state.started && this.duration) {
                name = `${texts.play}, ${spoken(this.duration, this.lang)}`;
            }
            ui.play.setAttribute('aria-label', name);
            // texts from the page go in as text, never as HTML
            ui.chapter.textContent = chapter.title ?? '';
            ui.now.hidden = !extra;
            ui.skip.hidden = !extra;
            ui.message.textContent = (this.failed && texts.error) || (state.done && texts.ended) || (extra && this.loading && texts.loading) || '';
            ui.message.hidden = !ui.message.textContent;
            // the appeal's link stays after the end
            const linked = extra ? chapter : state.done ? state.list.findLast((c) => c.href && c.button) : null;
            ui.link.hidden = !(linked?.href && linked.button);
            if (!ui.link.hidden) {
                ui.link.href = linked.href;
                ui.link.textContent = linked.button;
            }
            ui.note.hidden = ui.now.hidden && ui.message.hidden && ui.link.hidden;
            for (const el of [ui.back, ui.forward, ui.range, ui.time]) {
                el.hidden = extra;
            }
            // the keyboard focus must not stay on a hidden control
            if (focused?.closest('[hidden]')) {
                ui.play.focus();
            }
            const rate = `${this.number.format(this.audio.defaultPlaybackRate)}×`;
            ui.speed.textContent = rate;
            ui.speed.setAttribute('aria-label', `${texts.speed}: ${rate}`);
            this.length();
            this.shown = null;
            this.time();
        }

        /** the main chapter's length - kept, as the end reloads it without metadata */
        get duration() {
            const { duration } = this.audio;
            return this.chapter.main && Number.isFinite(duration) && duration > 0 ? duration : this.mainDuration;
        }

        length() {
            if (this.chapter.main) {
                this.mainDuration = this.duration;
            }
            this.ui.range.max = String(Math.ceil(this.duration));
        }

        /** written only when the shown text changes */
        time() {
            const { ui, duration, texts } = this;
            if (!this.bar) {
                return;
            }
            const position = this.dragging ? Number(ui.range.value) : this.played;
            const text = this.loading && !this.dragging ? texts.loading : duration ? `${clock(position)} / ${clock(duration)}` : clock(position);
            if (text === this.shown) {
                return;
            }
            this.shown = text;
            if (!this.dragging) {
                ui.range.value = String(Math.floor(position));
            }
            // a state for the fill, which WebKit has no pseudo-element for
            ui.range.style.setProperty('--aa-audio-progress', String(duration ? Math.min(1, position / duration) : 0));
            ui.time.textContent = text;
            const at = spoken(position, this.lang);
            ui.range.setAttribute('aria-valuetext', duration ? texts.of.replace('%1', at).replace('%2', spoken(duration, this.lang)) : at);
        }

        /** the lock screen position; the browser moves it on between the calls */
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

        /** the lock screen controls the player that plays now; Media Session is not Baseline */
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
