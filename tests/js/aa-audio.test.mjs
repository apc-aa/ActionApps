// <aa-audio>: which chapters play and in what order, what the player does at the end of one, the time it shows.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    clock, clockAs, cueAt, cues, fill, jump, nearEnd, partAt, partsOf, playlist, resolve, segments, shows, SKIP, spoken, start, step, steps,
} from '../../javascript/aa-audio/aa-audio.js';

const jingle = { src: '/a/jingle.mp3', title: 'Jingle' };
const article = { src: '/a/article.mp3', title: 'Article', main: true };
const appeal = (n) => ({ src: `/a/appeal${n}.mp3`, title: `Appeal ${n}`, pick: 'appeal', href: '/give', button: 'Give' });

/** random() returning the given values in turn, counting the calls */
const sequence = (...values) => {
    const random = () => values[random.calls++ % values.length];
    random.calls = 0;
    return random;
};

const names = (state) => state.emit.map((e) => e.name);

test('pick: one of a group, stable within a page view', () => {
    const chapters = [jingle, article, appeal(1), appeal(2), appeal(3)];

    assert.deepEqual(playlist(chapters, sequence(0), false), [jingle, article, appeal(1)]);
    assert.deepEqual(playlist(chapters, sequence(0.5), false), [jingle, article, appeal(2)]);
    assert.deepEqual(playlist(chapters, sequence(0.9999), false), [jingle, article, appeal(3)]);

    // one draw per group, so the same draw gives the same list
    const random = sequence(0.4, 0.9);
    const once = playlist([appeal(1), appeal(2), article, { ...jingle, pick: 'j' }, { ...jingle, src: '/b.mp3', pick: 'j' }], random, false);
    assert.equal(random.calls, 2);
    assert.deepEqual(once.map((c) => c.src), ['/a/appeal1.mp3', '/a/article.mp3', '/b.mp3']);
    assert.deepEqual(playlist([appeal(1), appeal(2)], sequence(0.4), false), playlist([appeal(1), appeal(2)], sequence(0.4), false));

    // random() of exactly 1 must not fall out of the group
    assert.deepEqual(playlist([appeal(1), appeal(2)], () => 1, false), [appeal(2)]);
});

test('ad is dropped without an ad source', () => {
    const chapters = [{ ad: true }, article, { ad: true }];
    assert.deepEqual(playlist(chapters, Math.random, false), [article]);
    assert.deepEqual(playlist(chapters, Math.random, true), chapters);
});

test('order is kept', () => {
    const chapters = [appeal(1), jingle, article, { ad: true }, appeal(2)];
    assert.deepEqual(playlist(chapters, sequence(0.9), true), [jingle, article, { ad: true }, appeal(2)]);
    assert.deepEqual(playlist(chapters, sequence(0), true), [appeal(1), jingle, article, { ad: true }]);
    assert.deepEqual(playlist([], Math.random, true), []);
});

test('the next chapter follows the end', () => {
    let s = start([jingle, article, appeal(1)]);
    assert.equal(s.index, 0);
    assert.equal(s.playing, false);

    s = step(s, 'play');
    assert.deepEqual(names(s), ['play']);
    assert.deepEqual(s.emit[0], { name: 'play', title: 'Jingle', index: 0 });

    // the pause the browser sends before ended does not reach step()
    s = step(s, 'ended');
    assert.equal(s.index, 1);
    assert.equal(s.playing, true);

    s = step(s, 'ended');
    assert.equal(s.index, 2);
    assert.equal(s.playing, true);

    // after the last one the player stops at the article, ready to play it again
    s = step(s, 'ended');
    assert.equal(s.index, 1);
    assert.equal(s.playing, false);
    assert.deepEqual(names(s), []);

    s = step(s, 'play');
    assert.equal(s.index, 1);
    assert.deepEqual(names(s), [], 'play is sent for the first start only');

    // a pause in the middle changes only playing
    const paused = step(s, 'pause');
    assert.equal(paused.index, 1);
    assert.equal(paused.playing, false);
});

test('only a non-main chapter can be skipped', () => {
    let s = step(start([jingle, article, appeal(1)]), 'play');
    s = step(s, 'skip');
    assert.equal(s.index, 1);
    assert.equal(s.playing, true);

    const same = step(s, 'skip');
    assert.equal(same.index, 1, 'the article can not be skipped');
    assert.deepEqual(names(same), []);

    s = step(step(s, 'ended'), 'skip');   // the appeal, the last one
    assert.equal(s.index, 1);
    assert.equal(s.playing, false);

    // skipped while paused: the next chapter waits for the play button
    const waiting = step(start([jingle, article]), 'skip');
    assert.equal(waiting.index, 1);
    assert.equal(waiting.playing, false);
});

test('complete fires once, after main', () => {
    let s = step(start([jingle, article, appeal(1)]), 'play');
    s = step(s, 'ended');
    assert.deepEqual(names(s), []);

    s = step(s, 'ended');
    assert.deepEqual(s.emit, [{ name: 'complete', title: 'Article', index: 1 }]);

    s = step(s, 'ended');   // the appeal
    assert.deepEqual(names(s), []);
    s = step(step(s, 'play'), 'ended');   // the article once more
    assert.deepEqual(names(s), [], 'complete is sent once');

    // skip does not complete the article - it can not skip it at all
    assert.deepEqual(names(step(step(start([article]), 'play'), 'skip')), []);
});

test('a seek to the end is not listening to the end', () => {
    // paused: the player stays at the end of the chapter - Firefox sends ended for a paused seek, Chromium does not
    let s = step(step(step(start([article, appeal(1)]), 'play'), 'pause'), 'ended');
    assert.equal(s.index, 0);
    assert.equal(s.playing, false);
    assert.equal(s.done, false);
    assert.deepEqual(names(s), [], 'nobody listened to the end');
    assert.equal(step(step(start([jingle, article]), 'main'), 'sought').index, 1, 'before Play too');

    // playing: the rest is skipped, the next chapter plays, the article is not complete
    s = step(step(start([jingle, article, appeal(1)], true), 'play'), 'sought');
    assert.equal(s.index, 2);
    assert.equal(s.playing, true);
    assert.deepEqual(names(s), []);
    assert.equal(s.completed, false);

    // the article played to its end later still completes
    s = step(s, 'ended');   // the appeal, the last one
    assert.equal(s.index, 1);
    s = step(step(s, 'play'), 'ended');
    assert.deepEqual(names(s), ['complete']);
});

test('steps: Play after a seek to the end keeps the emits of both', () => {
    const s = steps(step(start([article, { ad: true }, appeal(1)]), 'main'), 'play', 'sought');
    assert.equal(s.index, 1);
    assert.equal(s.playing, true);
    assert.deepEqual(names(s), ['play', 'ad']);
    assert.deepEqual(names(steps(s, 'pause')), [], 'emits already sent are not sent again');
});

test('nearEnd: only the last half second of a known duration', () => {
    assert.equal(nearEnd(120, 120), true);
    assert.equal(nearEnd(119.5, 120), true);
    assert.equal(nearEnd(119.4, 120), false);
    assert.equal(nearEnd(0, 120), false, 'a play after a paused seek to the end starts over');
    assert.equal(nearEnd(0, 0), false, 'no duration before the metadata come');
});

test('resolve: an address the browser can not parse is left out', () => {
    const base = 'https://example.org/cz/article/x';
    assert.equal(resolve('/a/b.mp3', base), 'https://example.org/a/b.mp3');
    assert.equal(resolve('https://example.org/a.mp3?q=příliš', base), 'https://example.org/a.mp3?q=p%C5%99%C3%ADli%C5%A1');
    assert.equal(resolve('https://exa mple.org/a.mp3', base), null);
    assert.equal(resolve('https://example.org:99999/a.mp3', base), null);
    assert.equal(resolve('', base), null);
    assert.equal(resolve(undefined, base), null, 'hand-written chapter without src');
});

test('an ad says it starts', () => {
    const ad = { ad: true, title: 'Advert' };
    let s = step(start([ad, article, ad]), 'play');
    assert.deepEqual(names(s), ['play', 'ad']);
    assert.deepEqual(s.emit[1], { name: 'ad', title: 'Advert', index: 0 });

    s = step(step(s, 'pause'), 'play');
    assert.deepEqual(names(s), [], 'a resumed ad is the same ad');

    s = step(step(s, 'skip'), 'ended');
    assert.deepEqual(names(s), ['complete', 'ad']);
    assert.equal(s.emit[1].index, 2);

    // reached while paused, the advert says it starts with the play button
    s = step(step(start([jingle, ad, article]), 'skip'), 'play');
    assert.deepEqual(names(s), ['play', 'ad']);
});

test('the player starts at the article when it already plays', () => {
    const s = start([jingle, article], true);
    assert.equal(s.index, 1);
});

test('clock formats minutes and hours', () => {
    assert.equal(clock(0), '0:00');
    assert.equal(clock(9.9), '0:09');
    assert.equal(clock(61), '1:01');
    assert.equal(clock(599), '9:59');
    assert.equal(clock(3599), '59:59');
    assert.equal(clock(3600), '1:00:00');
    assert.equal(clock(3725), '1:02:05');
    assert.equal(clock(NaN), '0:00', 'no duration before the metadata come');
    assert.equal(clock(Infinity), '0:00');
    assert.equal(clock(-5), '0:00');
});

test('done after the last chapter, until the next play', () => {
    let s = step(start([jingle, article, appeal(1)]), 'play');
    assert.equal(s.done, false);
    s = step(step(s, 'ended'), 'ended');
    assert.equal(s.done, false, 'the appeal still plays');
    s = step(s, 'ended');
    assert.equal(s.done, true);
    assert.equal(s.index, 1, 'ready at the article: Play again');
    assert.equal(step(s, 'pause').done, true);
    assert.equal(step(s, 'play').done, false);

    // a skipped appeal ends the list too
    assert.equal(step(step(step(start([article, appeal(1)]), 'play'), 'ended'), 'skip').done, true);
});

test('main: a seek before Play goes to the main chapter', () => {
    let s = step(start([jingle, appeal(1), article, appeal(2)]), 'main');
    assert.equal(s.index, 2);
    assert.equal(s.playing, false);
    assert.equal(s.started, false);
    assert.deepEqual(names(s), []);

    // at the main chapter it changes nothing
    assert.equal(step(s, 'main').index, 2);
    // after the last chapter a seek starts the article over
    const done = step(step(step(step(s, 'play'), 'ended'), 'ended'), 'main');
    assert.equal(done.index, 2);
    assert.equal(done.done, false);

    // the first Play then starts the main chapter and says so once
    s = step(s, 'play');
    assert.deepEqual(s.emit, [{ name: 'play', title: 'Article', index: 2 }]);
    s = step(s, 'ended');
    assert.deepEqual(names(s), ['complete']);
    assert.equal(s.index, 3);
});

test('spoken: a duration in words of the language, zero parts left out', () => {
    assert.equal(spoken(200, 'en'), '3 minutes, 20 seconds');
    assert.equal(spoken(200, 'cs').replace(/\s/g, ' '), '3 minuty a 20 sekund', 'ICU may join with a no-break space');
    assert.equal(spoken(180, 'en'), '3 minutes');
    assert.equal(spoken(3605, 'en'), '1 hour, 5 seconds');
    assert.equal(spoken(59.9, 'en'), '59 seconds', 'whole seconds, as clock()');
    assert.equal(spoken(0, 'en'), '0 seconds');
    assert.equal(spoken(NaN, 'en'), '0 seconds');
    assert.equal(spoken(61, 'x_invalid'), '1:01', 'an invalid language tag falls back to the clock');
});

test('skips: back 15, forward 30 seconds', () => {
    assert.deepEqual(SKIP, { back: 15, forward: 30 });
});

test('fill: numbered places, in any order and more times', () => {
    assert.equal(fill('Back %1 seconds', 15), 'Back 15 seconds');
    assert.equal(fill('%2 z %1, %1', 'a', 'b'), 'b z a, a');
    assert.equal(fill('%1 of %2', '$&'), '$& of %2', 'a missing value leaves its place');
});

/** a <li> as the player reads it: text nodes and elements, <b data-part> or another one */
const element = (part) => ({ nodeType: 1, matches: (selector) => part && selector === '[data-part]' });
const li = (...nodes) => ({ childNodes: nodes.map((n) => (typeof n === 'string' ? { nodeType: 3, textContent: n } : n)) });

test('shows: a note with only its part title shows nothing', () => {
    assert.equal(shows(li(element(true))), false);
    assert.equal(shows(li(element(true), ' \n ')), false);
    assert.equal(shows(li(element(true), ' Read more')), true);
    assert.equal(shows(li(element(true), element(false))), true, 'a link');
    assert.equal(shows(li()), false);
});

test('clockAs: the elapsed time as wide as the total', () => {
    assert.equal(clockAs(21, 200), '0:21');
    assert.equal(clockAs(21, 1140), '00:21');
    assert.equal(clockAs(610, 1140), '10:10');
    assert.equal(clockAs(21, 3725), '0:00:21');
    assert.equal(clockAs(754, 3725), '0:12:34');
    assert.equal(clockAs(21, 36000), '00:00:21');
    assert.equal(clockAs(0, 0), '0:00');
});

// the notes of a weekly digest as the player reads them from <ol class="aa-audio-cues">
const digest = cues([
    { at: 0, title: 'Water' },
    { at: 12 },
    { at: 95, title: 'Trees' },
    { at: 135 },
    { at: 165, title: 'Lynx', end: 200 },
    { at: NaN },
    { at: -3 },
    { at: 345, title: 'Coal' },
]);

test('cues: only usable starts, in time order', () => {
    assert.deepEqual(digest.map((c) => c.at), [0, 12, 95, 135, 165, 345]);
    assert.deepEqual(cues([{ at: 50 }, { at: 10 }]).map((c) => c.at), [10, 50]);
});

test('cueAt: a note lasts to its end, else to the next one', () => {
    assert.equal(cueAt(digest, 0), 0);
    assert.equal(cueAt(digest, 11.9), 0);
    assert.equal(cueAt(digest, 12), 1);
    assert.equal(cueAt(digest, 134), 2);
    assert.equal(cueAt(digest, 199), 4);
    assert.equal(cueAt(digest, 200), -1, 'data-end leaves a stretch without a note');
    assert.equal(cueAt(digest, 9999), 5, 'the last one lasts to the end');
    assert.equal(cueAt(cues([{ at: 65, end: 110 }]), 30), -1);
    assert.equal(cueAt([], 10), -1);
});

test('partsOf: lengths are the differences of starts, the last one up to the duration', () => {
    assert.deepEqual(partsOf(digest, 530).map((p) => [p.title, p.at, p.length]), [['Water', 0, 95], ['Trees', 95, 70], ['Lynx', 165, 180], ['Coal', 345, 185]]);
    assert.equal(partsOf(digest, 0).at(-1).length, 0, 'unknown until the duration is');
    assert.deepEqual(partsOf(cues([{ at: 65, end: 110 }]), 200), [], 'notes without a title: no parts');
});

test('partAt: the part playing; the first one also before its start', () => {
    const parts = partsOf(cues([{ at: 10, title: 'A' }, { at: 95, title: 'B' }]), 200);
    assert.equal(partAt(parts, 0), 0);
    assert.equal(partAt(parts, 94.9), 0);
    assert.equal(partAt(parts, 95), 1);
    assert.equal(partAt(parts, 1000), 1);
});

test('segments: the line split to scale, one piece without a duration or parts', () => {
    const parts = partsOf(digest, 530);
    const s = segments(parts, 530);
    assert.equal(s.length, 4);
    assert.deepEqual(s[0], [0, 95 / 530]);
    assert.deepEqual(s[3], [345 / 530, 185 / 530]);
    assert.ok(Math.abs(s.reduce((sum, [, w]) => sum + w, 0) - 1) < 1e-9, 'the pieces fill the line');
    assert.deepEqual(segments(parts, 0), [[0, 1]]);
    assert.deepEqual(segments(partsOf(cues([{ at: 0, title: 'Only' }]), 200), 200), [[0, 1]]);
    // a start past the duration does not draw outside the line
    assert.deepEqual(segments(partsOf(cues([{ at: 0, title: 'A' }, { at: 300, title: 'B' }]), 200), 200), [[0, 1], [1, 0]]);
});

test('jump: previous and next track among parts', () => {
    const parts = partsOf(cues([{ at: 0, title: 'A' }, { at: 95, title: 'B' }, { at: 165, title: 'C' }]), 530);
    assert.equal(jump(parts, 100, 1), 165);
    assert.equal(jump(parts, 100, -1), 95, 'back to the start of the part playing');
    assert.equal(jump(parts, 97.9, -1), 0, 'within its first 3 s: the part before');
    assert.equal(jump(parts, 98, -1), 95);
    assert.equal(jump(parts, 1, -1), 0, 'nothing before the first part');
    assert.equal(jump(parts, 200, 1), Infinity, 'after the last part: the end');
});
