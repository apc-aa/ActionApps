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
const advance = (s, emit) => {
    if (s.index + 1 < s.list.length) {
        const index = s.index + 1;
        const ad = s.playing && s.list[index].ad;
        if (ad) {
            emit.push(note('ad', s.list, index));
        }
        return { ...s, index, adAt: ad ? index : -1, emit };
    }
    return { ...s, index: mainIndex(s.list), playing: false, adAt: -1, emit };
};

/** A pure transition of the state on an event: play, pause, ended, skip. state.emit lists the events to send. */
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
        case 'ended': {
            const emit = [];
            let completed = s.completed;
            if (chapter.main && !completed) {
                emit.push(note('complete', s.list, s.index));
                completed = true;
            }
            return advance({ ...s, playing: true, completed }, emit);
        }
        case 'skip':
            return chapter.main ? s : advance(s, []);
        default:
            return s;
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
