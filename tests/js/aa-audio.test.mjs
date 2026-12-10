// <aa-audio>: which chapters play and in what order, what the player does at the end of one, the time it shows.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { clock, nearEnd, playlist, resolve, start, step } from '../../javascript/aa-audio/aa-audio.js';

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
    // paused: the next chapter waits for the play button
    let s = step(start([article, appeal(1)]), 'ended');
    assert.equal(s.index, 1);
    assert.equal(s.playing, false);
    assert.deepEqual(names(s), [], 'nobody listened to the end');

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
