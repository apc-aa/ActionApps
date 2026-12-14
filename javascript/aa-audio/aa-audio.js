/**
 * <aa-audio> — a player of chapters: the article, a jingle, an appeal (aa-audio@1, written by {audio}).
 *
 *   <aa-audio>
 *     <script type="application/json">{"chapters":[{"src":…,"title":…,"main":true}, {"ad":true}, …],
 *                                      "texts":{"player":…,"play":…,"pause":…,"skip":…,"speed":…,"position":…}}</script>
 *     <audio controls preload="none" src="<the main chapter>"></audio>
 *   </aa-audio>
 *
 * Chapter keys (AA\Audio\Chapters): src, title, label, main, href + button, pick.
 * Events (bubbling, detail {title, index} - index in the played list): aa-audio:play (the first start),
 * aa-audio:ad (an advert starts), aa-audio:complete (the main chapter played to its end).
 * The script hides the native controls and shows its own (attribute ready; playing while it plays); without
 * the script the <audio> plays the main chapter. Look: aa-audio.css, --aa-audio-* properties.
 * Pure functions are exported, so node --test imports this file without a DOM.
 */

/** Chapters to play: one chapter of each pick group (chosen once, so the page view keeps it), adverts only
 *  where an ad source is registered; the order stays. */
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

/** The state before the first step; the player starts at the main chapter when its sound already plays
 *  (the fallback <audio> was started before this script came). */
export const start = (list, mainPlaying = false) => ({
    list, index: mainPlaying ? mainIndex(list) : 0, playing: false, started: false, completed: false, adAt: -1, emit: [],
});

/** The next chapter after the current one ends or is skipped; after the last one the player stops at the main */
const advance = (s) => {
    if (s.index + 1 < s.list.length) {
        const index = s.index + 1;
        const ad = s.playing && s.list[index].ad;
        if (ad) {
            s.emit.push(note('ad', s.list, index));
        }
        return { ...s, index, adAt: ad ? index : -1 };
    }
    return { ...s, index: mainIndex(s.list), playing: false, adAt: -1 };
};

/** A pure transition of the state on an event: play, pause, ended (played to the end), sought (ended by a seek
 *  to the end), skip. The next chapter plays only when this one played; state.emit lists the events to send. */
export const step = (state, event) => {
    const s = { ...state, emit: [] };
    const chapter = s.list[s.index] ?? {};
    switch (event) {
        case 'play':
            if (!s.started) {
                s.emit.push(note('play', s.list, s.index));
            }
            // an advert reached while paused says it starts with the play button; a resumed one does not again
            if (chapter.ad && s.adAt !== s.index) {
                s.emit.push(note('ad', s.list, s.index));
                s.adAt = s.index;
            }
            return { ...s, playing: true, started: true };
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
        default:
            return s;
    }
};

/** Absolute address of a sound, or null for one the browser can not parse (a space in the host, a bad port).
 *  The URL is UTF-8 encoded, so a non-ASCII query is right on a page in another charset. */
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

/** m:ss, or h:mm:ss from an hour; 0:00 for a duration not known yet */
export const clock = (seconds) => {
    const all = Number.isFinite(seconds) && seconds > 0 ? Math.floor(seconds) : 0;
    const h = Math.floor(all / 3600);
    const m = Math.floor((all % 3600) / 60);
    const ss = String(all % 60).padStart(2, '0');
    return h ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`;
};

const RATES = [1, 1.25, 1.5, 2];

// {audio} sends the texts in the language of the page; the key names the control in hand-written markup
const TEXTS = Object.fromEntries(['player', 'play', 'pause', 'skip', 'speed', 'position'].map((key) => [key, key]));

// a seek closer to the end than this (in seconds) skips the rest, it is not listening to the end
const END = 0.5;

/** the position is in the last END seconds of a known duration */
export const nearEnd = (position, duration) => duration > 0 && position >= duration - END;

// the player whose chapter the lock screen shows - a page may have more of them
let sessionOwner = null;

const ICONS = '<svg class="aa-audio-icon-play" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M8 5v14l11-7z"/></svg>'
    + '<svg class="aa-audio-icon-pause" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M6 5h4v14H6zm8 0h4v14h-4z"/></svg>';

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
            // no ad player yet - an advert chapter is left out; so is a sound the browser can not address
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

        build() {
            const box = create(this, 'div', 'aa-audio-box', { role: 'group', 'aria-label': this.texts.player });
            this.ui = {
                play: create(box, 'button', 'aa-audio-play', { type: 'button' }),
                info: create(box, 'div', 'aa-audio-info'),
            };
            this.ui.play.innerHTML = ICONS;
            this.ui.title = create(this.ui.info, 'span', 'aa-audio-title');
            this.ui.label = create(this.ui.info, 'span', 'aa-audio-label');
            this.ui.link = create(box, 'a', 'aa-audio-link');
            this.ui.skip = create(box, 'button', 'aa-audio-skip', { type: 'button' });
            this.ui.skip.textContent = this.texts.skip;
            this.ui.speed = create(box, 'button', 'aa-audio-speed', { type: 'button' });
            this.ui.seek = create(box, 'div', 'aa-audio-seek');
            this.ui.range = create(this.ui.seek, 'input', 'aa-audio-range', {
                type: 'range', min: '0', max: '0', step: '1', value: '0', 'aria-label': this.texts.position,
            });
            this.ui.time = create(this.ui.seek, 'span', 'aa-audio-time');
            try {
                this.number = new Intl.NumberFormat(document.documentElement.lang || undefined);
            } catch {
                this.number = new Intl.NumberFormat();   // the lang attribute is not a valid language tag
            }
        }

        listen() {
            const { audio, ui } = this;
            // play() right in the click: iOS lets play only an element started by a tap
            ui.play.addEventListener('click', () => (audio.paused ? this.play() : audio.pause()));
            ui.skip.addEventListener('click', () => this.apply(step(this.state, 'skip')));
            // a new src keeps the default rate, so the speed applies to every chapter
            ui.speed.addEventListener('click', () => {
                audio.playbackRate = audio.defaultPlaybackRate = RATES[(RATES.indexOf(audio.defaultPlaybackRate) + 1) % RATES.length];
                this.render();
            });
            // a drag moves only the shown time; the sound seeks once, when the range is let go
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
            // change does not come when the drag is cancelled or the pointer is let go outside the page
            for (const event of ['change', 'pointerup', 'pointercancel', 'blur']) {
                ui.range.addEventListener(event, release);
            }
            audio.addEventListener('play', () => this.onPlay());
            // the browser pauses at the end of a chapter; the player plays on with the next one
            audio.addEventListener('pause', () => audio.ended || this.apply(step(this.state, 'pause')));
            audio.addEventListener('ended', () => {
                const event = this.sought ? 'sought' : 'ended';
                this.sought = false;
                this.apply(step(this.state, event));
            });
            // a broken jingle or appeal must not stop the article; a broken article is not retried
            audio.addEventListener('error', () => this.apply(step(this.state, this.chapter.main ? 'pause' : 'skip')));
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

        /** a seek to the end (the range, the lock screen) skips the rest, it does not complete the chapter */
        seek(seconds) {
            const { audio } = this;
            this.sought = nearEnd(seconds, this.duration);
            audio.currentTime = seconds;
        }

        play() {
            this.audio.play().catch(() => {});   // a refused or failed start: the error event handles a broken file
        }

        /** the current chapter into the one <audio> element */
        load() {
            if (this.chapter.url !== this.audio.src) {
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
            for (const { name, title, index } of next.emit) {
                this.dispatchEvent(new CustomEvent(`aa-audio:${name}`, { bubbles: true, detail: { title, index } }));
            }
            this.render();
        }

        render() {
            const { ui, texts, chapter } = this;
            const focused = this.contains(document.activeElement) ? document.activeElement : null;
            ui.play.setAttribute('aria-label', this.state.playing ? texts.pause : texts.play);
            // texts from the page go in as text, never as HTML
            ui.title.textContent = chapter.title ?? '';
            ui.label.textContent = chapter.label ?? '';
            ui.label.hidden = !chapter.label;
            ui.link.hidden = !(chapter.href && chapter.button);
            if (!ui.link.hidden) {
                ui.link.href = chapter.href;
                ui.link.textContent = chapter.button;
            }
            ui.skip.hidden = !!chapter.main;
            ui.seek.hidden = !chapter.main;
            // the keyboard focus must not stay on a hidden control
            if (focused?.closest('[hidden]')) {
                ui.play.focus();
            }
            const rate = `${this.number.format(this.audio.defaultPlaybackRate)}×`;
            ui.speed.textContent = rate;
            ui.speed.setAttribute('aria-label', `${texts.speed}: ${rate}`);
            this.length();
            this.time();
        }

        /** the article reloaded after the last chapter has no metadata (preload none), so its known length is kept */
        get duration() {
            if (Number.isFinite(this.audio.duration)) {
                return this.audio.duration;
            }
            return this.chapter.main ? this.mainDuration ?? 0 : 0;
        }

        /** length of the range - for the main chapter only */
        length() {
            if (this.chapter.main) {
                if (Number.isFinite(this.audio.duration)) {
                    this.mainDuration = this.audio.duration;
                }
                this.ui.range.max = String(Math.ceil(this.duration));
            }
        }

        /** position and time - for the main chapter only; written only when the shown second changes */
        time() {
            const { audio, ui, duration } = this;
            if (!this.chapter.main) {
                return;
            }
            const position = this.dragging ? Number(ui.range.value) : audio.currentTime;
            const text = duration ? `${clock(position)} / ${clock(duration)}` : clock(position);
            if (text === this.shown) {
                return;
            }
            this.shown = text;
            if (!this.dragging) {
                ui.range.value = String(Math.floor(position));
            }
            ui.time.textContent = text;
            ui.range.setAttribute('aria-valuetext', text);
        }

        /** the position on the lock screen; the browser moves it on by itself between these calls */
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
                // a browser that refuses the position: the lock screen shows none
            }
        }

        /** the lock screen controls the player that plays now; Media Session is not Baseline yet */
        session() {
            const session = navigator.mediaSession;
            if (!session) {
                return;
            }
            const chapter = this.chapter;
            sessionOwner = this;
            this.sessionIndex = this.state.index;
            if (globalThis.MediaMetadata) {
                session.metadata = new MediaMetadata({ title: chapter.title ?? '', artist: chapter.label ?? '', album: document.title });
            }
            const handle = (action, handler) => {
                try {
                    session.setActionHandler(action, handler);
                } catch {
                    // the browser does not know the action
                }
            };
            handle('play', () => this.play());
            handle('pause', () => this.audio.pause());
            handle('seekto', chapter.main ? (d) => this.seek(d.seekTime) : null);
            handle('nexttrack', chapter.main ? null : () => this.apply(step(this.state, 'skip')));
        }
    });
}
