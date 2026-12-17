<?php

declare(strict_types=1);

namespace AA\Audio;

use AA\Util\Langs;
use AA\Util\ScriptTag;

/** Chapters of the <aa-audio> player: the article, a jingle, an appeal - parameters of {audio} in, HTML out.
 *
 *  A chapter is an array with the keys
 *    src    - address of the sound: http(s):// or a path from the root of the web (else the chapter is left out)
 *    main   - true for the content; the player shows progress for it, and without it nothing is played
 *    title  - name of the chapter
 *    href   - link of the chapter button (an appeal: "Give"), same addresses as src; button - its text
 *    pick   - group name: the browser plays one random chapter of the group (the page is cached for everyone)
 *    label  - line under the title until a note replaces it ("Read by a synthetic voice")
 *    mark   - short mark in the corner of the player, shown all the time ("AI voice"); of the main chapter
 *    image  - picture of the chapter for the lock screen, same addresses as src
 *  or ['ad' => true] - an advert, played only where the page registers an ad source.
 *  The main chapter gets duration from its file (withDuration()): the player shows the length before the
 *  sound is loaded (preload="none"); a template can not set it.
 *  Values come from aliases, which print HTML: texts are taken as plain text, addresses with entities decoded.
 *
 *  The player reads <script type="application/json">{"chapters":[…],"texts":{…}}</script> inside the element;
 *  texts has the keys player, play, pause, skip, speed, position, back, forward, again, loading, error,
 *  ended, now, of, paused, part, parts. The <audio> beside it plays the main chapter where the script is missing.
 *
 *  Timed notes and parts of the main chapter come as HTML of the page, see isCues():
 *    <ol class="aa-audio-cues"><li data-at="95" [data-end="135"]><b data-part>Part title</b> any HTML</li>…</ol>
 *  The list is written into the element as it is, inside <template class="aa-audio-cues">: an <ol> would close
 *  a <p> around the player. The player shows the item of the current second and splits its line at the items
 *  with <b data-part>; without the script the notes are not shown. */
final class Chapters
{
    private const TEXTS = ['title', 'button', 'pick', 'label', 'mark'];

    /** start of the list of notes: <ol> with the class aa-audio-cues, other attributes and classes allowed */
    private const CUES = '~^<ol\b[^>]*?\sclass\s*=\s*(["\']?)(?:[^"\'>]*\s)?aa-audio-cues(?=[\s"\'>])~i';

    /** a full address or a path from the root - not "//host" nor "/\host", which browsers take for another host;
     *  which schemes may be used decides IsNavigableUrl() */
    private const ADDRESS = '~^(?:[a-z][a-z0-9+.-]*://[^\s/\\\\]|/(?![/\\\\]))[^\x00-\x1F\x7F]*$~iD';

    /** @param array<mixed> $params parameters of {audio} without the list of notes, in UTF-8
     *  @return list<array<string, string|bool|float>> */
    public static function parse(array $params): array
    {
        $chapters = [];
        foreach (array_values($params) as $i => $param) {
            $param = trim((string) $param);
            if ($param === '') {   // a view without rows
                continue;
            }
            if ($param === 'ad') {
                $chapters[] = ['ad' => true];
                continue;
            }
            $found = self::decode($param);
            if ($found === null) {
                warn('{audio}: parameter ' . ($i + 1) . ' is neither a chapter nor "ad"');
                continue;
            }
            foreach ($found as $raw) {
                if ($chapter = self::chapter($raw)) {
                    $chapters[] = $chapter;
                }
            }
        }
        return $chapters;
    }

    /** The chapters with the length of the first main chapter, which is the one played as the content
     *  @param list<array<string, string|bool|float>> $chapters from parse()
     *  @param callable(string): ?float $length seconds of the sound at an address, null when unknown
     *  @return list<array<string, string|bool|float>> */
    public static function withDuration(array $chapters, callable $length): array
    {
        foreach ($chapters as $i => $chapter) {
            if ($chapter['main'] ?? false) {
                $seconds = $length((string) $chapter['src']);
                if (($seconds !== null) && is_finite($seconds) && ($seconds > 0)) {
                    $chapters[$i]['duration'] = $seconds;
                }
                break;
            }
        }
        return $chapters;
    }

    /** Is the parameter the list of notes and parts? It is output of the site's template, written as it is.
     *  Only ASCII is tested, so it works on the bytes of a page in any charset. */
    public static function isCues(mixed $param): bool
    {
        return is_string($param) && preg_match(self::CUES, ltrim($param)) === 1;
    }

    /** <aa-audio> element, or '' when no main chapter has a sound - no player and no advert without content
     *  @param list<array<string, string|bool|float>> $chapters from parse()
     *  @param string $cues the parameter isCues() recognised, in the charset of the page, or '' */
    public static function html(array $chapters, string $cues = ''): string
    {
        $main = null;
        foreach ($chapters as $chapter) {
            if ($chapter['main'] ?? false) {
                $main = (string) $chapter['src'];
                break;
            }
        }
        if ($main === null) {
            return '';
        }

        $texts = [
            'player'   => _m('Audio player'),
            'play'     => _m('Play'),
            'pause'    => _m('Pause'),
            'skip'     => _m('Skip'),
            'speed'    => _m('Playback speed'),
            'position' => _m('Position'),
            // the player fills in its seconds
            'back'     => _m('Back %1 seconds'),
            'forward'  => _m('Forward %1 seconds'),
            'again'    => _m('Play again'),
            'loading'  => _m('Loading...'),
            'error'    => _m('The audio could not be loaded'),
            'ended'    => _m('Finished'),
            'now'      => _m('Now playing'),
            // the position of the slider in words: "20 seconds of 3 minutes"
            'of'       => _m('%1 of %2'),
            'paused'   => _m('Paused'),
            // a part of a longer audio, e.g. one story of a weekly digest: "Part 2 of 6"
            'part'     => _m('Part %1 of %2'),
            'parts'    => _m('Parts: %1'),
        ];
        if (!Langs::isUTF()) {
            $texts = ConvertEncodingDeep($texts, Langs::getCharset());
        }
        // \uXXXX escapes keep the JSON in ASCII, so it reads the same on a page in any charset
        $json = json_encode(['chapters' => $chapters, 'texts' => $texts], ScriptTag::JS_JSON | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return '';
        }
        // UTF-8 bytes of the address percent-encoded: the attribute is then right on a page in any charset
        $src = preg_replace_callback('/[\x80-\xFF]/', static fn(array $m): string => rawurlencode($m[0]), $main) ?? '';

        return '<aa-audio><script type="application/json">' . $json . '</script>'
            . '<audio controls preload="none" src="' . safe($src) . '"></audio>'
            . (($cues = trim($cues)) === '' ? '' : '<template class="aa-audio-cues">' . $cues . '</template>') . '</aa-audio>';
    }

    /** One object, more objects separated by commas (output of a view) or a JSON array of them; null for anything else
     *  @return list<array<mixed>>|null */
    private static function decode(string $param): ?array
    {
        // a row format of a view usually ends each row with the comma
        $list = json_decode('[' . rtrim($param, ", \t\r\n") . ']', true);
        if (is_array($list) && (count($list) === 1) && is_array($list[0]) && $list[0] && array_is_list($list[0])) {
            $list = $list[0];
        }
        if (!is_array($list) || !$list) {
            return null;
        }
        foreach ($list as $object) {
            if (!is_array($object) || ($object && array_is_list($object))) {
                return null;
            }
        }
        return $list;
    }

    /** @param array<mixed> $raw
     *  @return array<string, string|bool|float> empty when the chapter has no usable sound */
    private static function chapter(array $raw): array
    {
        $src = self::address($raw['src'] ?? null);
        if ($src === null) {
            return [];
        }
        $chapter = ['src' => $src];
        $main    = $raw['main'] ?? null;
        if (is_scalar($main) && $main) {   // "0" is false too
            $chapter['main'] = true;
        }
        foreach (self::TEXTS as $key) {
            if (($text = self::text($raw[$key] ?? null)) !== '') {
                $chapter[$key] = $text;
            }
        }
        if (($image = self::address($raw['image'] ?? null)) !== null) {
            $chapter['image'] = $image;
        }
        if (($raw['href'] ?? '') !== '') {
            $href = self::address($raw['href']);
            if ($href === null) {   // a refused link takes its button, not the chapter
                unset($chapter['button']);
            } else {
                $chapter['href'] = $href;
            }
        }
        return $chapter;
    }

    /** the address with entities decoded and spaces around trimmed, or null when it may not be played or followed */
    private static function address(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $url = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return (preg_match(self::ADDRESS, $url) && IsNavigableUrl($url)) ? $url : null;
    }

    /** plain text of an alias output: "Bees &amp; honey<br>" is "Bees & honey" */
    private static function text(mixed $value): string
    {
        if (!is_scalar($value) || is_bool($value)) {
            return '';
        }
        // a tag which breaks the line stands for a space; '<' which starts no tag is text ("I <3 bees")
        $text = preg_replace(['~<(?=/?(?:br|p|div|li)\b)~i', '~<(?![a-z/!?])~i'], [' <', '&lt;'], (string) $value) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[ \t\r\n]+/', ' ', $text) ?? '');
    }
}
