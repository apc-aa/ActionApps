<?php

namespace AA\Util;

class Txt
{
    public static function decoratedName(string $name, bool $deleted = false): string
    {
        return $deleted ? (Langs::isUTF() ? "××× $name ×××" : "xxx $name xxx") : $name;
    }

    /** shorten with possible ellipsis character */
    public static function shorten(string $str, int $len = 20, string $ellipsis = "…"): string
    {
        return (self::strlen($str) > $len) ? self::substr($str, 0, $len - strlen($ellipsis)) . $ellipsis : $str;
    }

    /** Shorten to $len by eliding the MIDDLE, keeping head and tail.
     *
     *  Use instead of {@see shorten()} when the end of the string is as
     *  identifying as its start - a numbered series, an author, a filename
     *  extension - so that cutting the end would collapse distinct values.
     *
     *  Counts graphemes, not bytes, and never returns more than $len of them -
     *  a string already within $len comes back untouched.
     *
     *  The odd grapheme goes to the TAIL (length 21 gives a 9 + marker + 11
     *  split), matching what {shorten:<text>:<len>:3} and the option labels at
     *  formutil.php:2738 have always rendered.
     *
     *  $marker replaces the elided middle. Callers that need the result to stay
     *  within a restricted alphabet pass their own - {@see \Files::escape()} uses
     *  a digest, because a filename may hold no "…".
     */
    public static function shortenMiddle(string $str, int $len = 20, string $marker = "…"): string
    {
        if (self::strlen($str) <= $len) {
            return $str;
        }
        $budget = $len - self::strlen($marker);
        if ($budget < 2) {              // no room for a head and a tail around the marker
            return self::substr($marker, 0, max($len, 0));
        }
        $head_len = intdiv($budget - 1, 2);
        return self::substr($str, 0, $head_len) . $marker . self::substr($str, $head_len - $budget);
    }

    /** Valid UTF-8 of at most $bytes, for a column of that size: invalid bytes become
     *  mb_substitute_character, and the cut never splits a character. */
    public static function utf8Cut(string $s, int $bytes): string
    {
        return mb_strcut(mb_scrub($s, 'UTF-8'), 0, max(0, $bytes), 'UTF-8');
    }

    // --- UTF-aware string primitives (canonical home; the global aa_*() in
    //     include/util.php now delegate here). grapheme_/mb_ per tonsky.me/blog/unicode. ---

    /** UTF-aware strlen (grapheme count). grapheme_strlen() returns null for
     *  invalid UTF-8 (e.g. raw bytes in a debug print_r() dump); fall back to
     *  byte length so length-dependent callers like shorten() stay robust. */
    public static function strlen($text): int|false
    {
        $text = (string) $text;
        return grapheme_strlen($text) ?? strlen($text);
    }

    /** UTF-aware substr. */
    public static function substr($text, $start, ?int $len = null): string
    {
        return mb_substr((string) $text, (int) $start, $len);
    }

    /** UTF-aware strpos. */
    public static function strpos($haystack, $needle, $offset = 0): int|false
    {
        return mb_strpos((string) $haystack, (string) $needle, (int) $offset);
    }

    /** UTF-aware strrpos. */
    public static function strrpos($haystack, $needle, $offset = 0): int|false
    {
        return mb_strrpos((string) $haystack, (string) $needle, (int) $offset);
    }

    /** HTML-escape for output. ENT_QUOTES|ENT_HTML5; legacy charset ISO-8859-1. */
    public static function safe($var = ''): string
    {
        return htmlspecialchars((string) ($var ?? ''), ENT_QUOTES | ENT_HTML5, 'ISO-8859-1');
    }

    /** Escape for XML attribute/content contexts (UTF-8). */
    public static function safexml($var = ''): string
    {
        return htmlspecialchars((string) ($var ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_XML1, 'UTF-8');
    }

    /** Text of an HTML fragment for <title> or an attribute: no tags, entities decoded (to UTF-8), one line, escaped once.
     *  The value must not bring template code in: a '{' or '}' which only an entity spelled stays an entity,
     *  and so does the '_#' of an alias which the value does not spell itself, letter by letter. */
    public static function htmlToSafeText(string $html): string
    {
        $text = preg_replace('~<(script|style)\b.*?(?:</\1\s*>|\z)~is', ' ', $html) ?? $html;
        // a tag which breaks the line stands for a space (<p>a</p><p>b</p> is not "ab"), <b>N</b>ame stays one word
        $text = preg_replace('~<(?=/?(?:br|p|div|li|ul|ol|dl|dt|dd|h[1-6]|table|caption|tr|td|th|blockquote|hr|pre|img|option|address|section|article|header|footer|nav|aside|main|figure|figcaption|details|summary)\b)~i', ' <', $text) ?? $text;
        // '<' which starts no tag is text ("<100", "I <3"): strip_tags() would drop the rest of the value
        $text = preg_replace('~<(?![a-z/!?])~i', '&lt;', $text) ?? $text;
        // strip_tags() leaves no NUL byte and no entity decodes to one: NUL marks the braces typed in the text
        $text = str_replace(['{', '}'], ["\0{", "\0}"], strip_tags($text));
        $text = str_replace("\u{a0}", ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // the /u pattern refuses invalid UTF-8 - the text must not get lost for that
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? preg_replace('/\s+/', ' ', $text) ?? $text, ' ');
        $text = strtr(self::safe($text), ["\0{" => '{', "\0}" => '}', '{' => '&#123;', '}' => '&#125;']);
        // an alias is '_#' and the 8 bytes after it; decoding or a dropped tag can put one together ("_#HEAD&#76;INE")
        return preg_replace_callback(
            '/_#(?=(.{0,8}))/s',
            static fn(array $m): string => strlen($m[1]) === 8 && str_contains($html, '_#' . $m[1]) ? '_#' : '_&#35;',
            $text,
        ) ?? self::aliasesAsText($text);
    }

    /** HTML in which no enclosing template substitutes an _#ALIAS - the browser shows '_#' again
     *  (not inside <script> or <style>, which it does not decode) */
    public static function aliasesAsText(string $html): string
    {
        return str_replace('_#', '_&#35;', $html);
    }

    /** small key -> value table for logs, ... (styled by .aa-log-entry in admin-ecn.css) */
    public static function keyValTable(array $arr, bool $html = false): string
    {
        $ret = '';
        foreach ($arr as $name => $val) {
            $name = $html ? $name : safe($name);
            $val  = $html ? $val : safe(trim($val));
            if ($val !== '') {
                $ret .= "<div class=aa-log-entry><label>$name</label><span>$val</span></div>";
            }
        }
        return '<div class=aa-log-entry>' . $ret . '</div>';
    }

    /** enhance value - item_id, date */
    public static function richValue(mixed $value): string
    {
        if (is_long_id($value)) {
            return Adminlink::itemLink($value);
        }
        if ((int) $value >= 883609200 && (int) $value <= 2208985200) {   // 1998 - 2040
            return $value . self::additionalInfo([date("Y-m-d H:i", (int) $value)]);
        }
        return safe($value);
    }

    /** Prints additional info box */
    public static function additionalInfo(array $texts): string
    {
        return '<div class="tabhlp">' . implode(' | ', $texts) . "</div>";
    }

    /** Prefixes all  */
    public static function prefixArrayKeys(array $arr, string $prefix): array
    {
        $ret = [];
        foreach ($arr as $k => $v) {
            $ret[$prefix . $k] = $v;
        }
        return $ret;
    }

    /** Base64url encode (RFC 4648 §5, no padding). */
    public static function bin2url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** Base64url decode. Tolerant: accepts missing padding and mixed +/-_ alphabets.
     *  Returns false on undecodable input (matches base64_decode semantics).
     *  @param bool $strict false also for a character outside the alphabet - for data an outsider sends
     */
    public static function url2bin(string $data, bool $strict = false): false|string
    {
        return base64_decode(str_pad(strtr($data, '-_', '+/'), strlen($data) % 4, '='), $strict);
    }
}
