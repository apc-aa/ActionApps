<?php

declare(strict_types=1);

namespace AA\Tts;

/** The text a voice reads aloud: plain text of the item, cut into parts the service takes in one request.
 *  Not html2text(): it writes link addresses and <hr> as text, and the voice would read them. */
final class Text
{
    /** marks the end of a block element; strip_tags() would remove a NUL */
    private const BLOCK_END = "\x1E";

    private const BLOCKS = 'p|div|br|hr|h[1-6]|li|ul|ol|dl|dt|dd|table|caption|tr|td|th|blockquote|pre|address'
        . '|section|article|header|footer|nav|aside|main|figure|figcaption|details|summary|option|form|fieldset|legend';

    /** a sentence, or a block, ends in one of these - a closing quote or bracket may follow */
    private const STOP = '[.!?…:;,]["\'“”‘’»«)\]]?';

    /** where a text too long for one request may be cut: sentence end, then comma, then any space */
    private const CUTS = ['/(?<=[.!?…]|[.!?…]["\'“”‘’»)\]]) /u', '/(?<=[,;:]) /u', '/ /'];

    /** Plain UTF-8 text of an HTML fragment in $charset, one line.
     *  Links keep their text, addresses, images and ornaments go; the end of a block ends a sentence,
     *  a missing stop is added - the voice makes no pause otherwise. */
    public static function plain(string $html, string $charset = 'utf-8'): string
    {
        $text = self::toUtf8(str_replace(self::BLOCK_END, '', $html), $charset);
        $text = preg_replace('~<(script|style)\b.*?(?:</\1\s*>|\z)~isu', ' ', $text) ?? '';
        $text = preg_replace('/[\r\n]+/', ' ', $text) ?? '';
        $text = preg_replace('~<(?=/?(?:' . self::BLOCKS . ')\b)~iu', self::BLOCK_END . '<', $text) ?? '';
        // '<' which starts no tag is text ("a <3 b"): strip_tags() would drop the rest of the article
        $text = preg_replace('~<(?![a-z/!?])~iu', '&lt;', $text) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $sentences = [];
        foreach (explode(self::BLOCK_END, $text) as $block) {
            $block = preg_replace('/[\x{AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $block) ?? '';
            $block = preg_replace('/[\pZ\s\pC]+/u', ' ', $block) ?? '';
            // the URL keeps the stop or bracket behind it
            $block = preg_replace('~\s*\bhttps?://[^\s<>"]*[^\s<>".,;:!?)\]}\'“”»]~iu', '', $block) ?? '';
            $block = preg_replace('/\(\s*\)|\[\s*\]/u', '', $block) ?? '';
            // a row of dashes, stars, ... ("-----", "* * *"); not "..." or "!!!"
            $block = preg_replace('/([-_=*~#+•·—–|\/\\\\])(?: ?\1){2,}/u', '', $block) ?? '';
            $block = trim(preg_replace('/ {2,}/', ' ', $block) ?? '');
            if (!preg_match('/[\pL\pN]/u', $block)) {
                continue;
            }
            $sentences[] = preg_match('/' . self::STOP . '$/u', $block) ? $block : $block . '.';
        }
        return implode(' ', $sentences);
    }

    /** $text cut into parts of at most $max_bytes, at a sentence end where it can be, then at a comma, then at a space.
     *  Joined with one space the parts give $text back, except for a word longer than the limit, cut where
     *  a character ends. A blank part is left out - the service answers it with empty audio.
     *  @return list<string> */
    public static function parts(string $text, int $max_bytes = 4500): array
    {
        if ($max_bytes < 4) {
            throw new \ValueError('Text::parts() needs at least 4 bytes for a part, one UTF-8 character');
        }
        return array_values(array_filter(self::cut($text, $max_bytes, 0), static fn(string $part): bool => trim($part) !== ''));
    }

    /** Short hex digest of the text and the voice set for it: when either changes, the audio is made anew */
    public static function fingerprint(string $text, string $voice): string
    {
        return substr(hash('sha256', $voice . "\0" . $text), 0, 16);
    }

    /** @return list<string> */
    private static function cut(string $text, int $max, int $level): array
    {
        if (strlen($text) <= $max) {
            return [$text];
        }
        if ($level >= count(self::CUTS)) {
            $parts = [];
            for ($offset = 0, $len = strlen($text); $offset < $len; $offset += strlen($part)) {
                $part    = mb_strcut($text, $offset, $max, 'UTF-8');
                $part    = ($part === '') ? substr($text, $offset, $max) : $part;   // a byte which is no character
                $parts[] = $part;
            }
            return $parts;
        }
        $parts   = [];
        $current = null;
        foreach (preg_split(self::CUTS[$level], $text) ?: [$text] as $piece) {
            if (($current !== null) && (strlen($current) + 1 + strlen($piece) <= $max)) {
                $current .= ' ' . $piece;
                continue;
            }
            if ($current !== null) {
                $parts[] = $current;
            }
            $smaller = self::cut($piece, $max, $level + 1);
            $current = array_pop($smaller);
            array_push($parts, ...$smaller);
        }
        $parts[] = (string) $current;
        return $parts;
    }

    /** Valid UTF-8 whatever the charset of the slice; a byte which is no character is left out */
    private static function toUtf8(string $text, string $charset): string
    {
        $from = preg_match('/^(utf-?8)?$/i', $charset) ? 'UTF-8' : $charset;
        // iconv() fails on an unknown charset - the text is then read as UTF-8, not lost
        $utf = @iconv($from, 'UTF-8//IGNORE', $text);
        if (!is_string($utf)) {
            $utf = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        }
        return is_string($utf) ? $utf : mb_scrub($text, 'UTF-8');
    }
}
