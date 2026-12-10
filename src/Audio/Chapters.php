<?php

declare(strict_types=1);

namespace AA\Audio;

use AA\Util\Langs;

/** Chapters of the <aa-audio> player: the article, a jingle, an appeal - parameters of {audio} in, HTML out.
 *
 *  A chapter is an array with the keys
 *    src    - address of the sound: http(s):// or a path from the root of the web (else the chapter is left out)
 *    title  - name of the chapter
 *    main   - true for the content; the player shows progress for it, and without it nothing is played
 *    href   - link of the chapter button (an appeal: "Give"), same addresses as src; button - its text
 *    pick   - group name: the browser plays one random chapter of the group (the page is cached for everyone)
 *    label  - line under the title ("Read by a synthetic voice")
 *  or ['ad' => true] - an advert, played only where the page registers an ad source.
 *
 *  The player reads <script type="application/json">{"chapters":[…],"texts":{…}}</script> inside the element;
 *  texts has the keys player, play, pause, skip, speed, position. The <audio> beside it plays the main
 *  chapter where the script is missing. */
final class Chapters
{
    private const KEYS = ['src', 'title', 'main', 'href', 'button', 'pick', 'label'];

    /** http(s) with a host, or a path from the root - not "//host" nor "/\host", which browsers take for another host */
    private const ADDRESS = '~^(?:https?://[^\s/\\\\]|/(?![/\\\\]))[^\x00-\x1F\x7F]*$~iD';

    /** @param array<mixed> $params parameters of {audio}, in UTF-8
     *  @return list<array<string, string|bool>> */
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

    /** <aa-audio> element, or '' when no main chapter has a sound - no player and no advert without content
     *  @param list<array<string, string|bool>> $chapters from parse() */
    public static function html(array $chapters): string
    {
        $main = null;
        foreach ($chapters as $chapter) {
            if (($chapter['main'] ?? false) && (($chapter['src'] ?? '') !== '')) {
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
        ];
        if (!Langs::isUTF()) {
            $texts = ConvertEncodingDeep($texts, Langs::getCharset());
        }
        // \uXXXX escapes keep the JSON in ASCII, so it reads the same on a page in any charset;
        // HEX_TAG and HEX_AMP: a title can close neither the script nor start an HTML comment
        $json = json_encode(
            ['chapters' => $chapters, 'texts' => $texts],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        if ($json === false) {
            return '';
        }
        // UTF-8 bytes of the address percent-encoded: the attribute is then right on a page in any charset
        $src = preg_replace_callback('/[\x80-\xFF]/', static fn(array $m): string => rawurlencode($m[0]), $main) ?? '';

        return '<aa-audio><script type="application/json">' . $json . '</script>'
            . '<audio controls preload="none" src="' . safe($src) . '"></audio></aa-audio>';
    }

    /** One object or more objects separated by commas (output of a view); null for anything else
     *  @return list<array<mixed>>|null */
    private static function decode(string $param): ?array
    {
        // a row format of a view usually ends each row with the comma
        $list = json_decode('[' . rtrim($param, ", \t\r\n") . ']', true);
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
     *  @return array<string, string|bool> empty when the chapter has no usable sound */
    private static function chapter(array $raw): array
    {
        $src = $raw['src'] ?? '';
        if (!is_string($src) || !preg_match(self::ADDRESS, $src)) {
            return [];
        }
        $chapter = [];
        foreach (self::KEYS as $key) {
            $value = $raw[$key] ?? null;
            if ($key === 'main') {
                if (is_scalar($value) && $value) {   // "0" is false too
                    $chapter['main'] = true;
                }
            } elseif (is_scalar($value) && !is_bool($value) && ((string) $value !== '')) {
                $chapter[$key] = (string) $value;
            }
        }
        if (isset($chapter['href']) && !preg_match(self::ADDRESS, $chapter['href'])) {
            unset($chapter['href'], $chapter['button']);
        }
        return $chapter;
    }
}
