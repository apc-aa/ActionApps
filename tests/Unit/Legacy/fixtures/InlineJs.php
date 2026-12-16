<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy\Fixtures;

/**
 * What a browser runs from the markup of a command: an inline handler is HTML-decoded first and then
 * parsed as JavaScript, so a value must be escaped for both, in this order.
 */
trait InlineJs
{
    /** the handler in attribute $attr of the first element having it, as the browser runs it */
    private static function handler(string $html, string $attr = 'onclick'): string
    {
        self::assertSame(1, preg_match('/\s' . $attr . '="([^"]*)"/', $html, $m), $html);
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** values of the single-quoted string literals of $js, in order - a quote that ends a literal early shifts them */
    private static function jsStrings(string $js): array
    {
        preg_match_all("/'((?:[^'\\\\\\n]|\\\\.)*)'/s", $js, $m);
        return array_map('stripcslashes', $m[1]);
    }

    /** What a value means that is no HTML (an address, a selector, a plain text) and that the template wrote for
     *  an attribute: its &amp; or &quot; are the characters, as the browser read them when the value was written raw. */
    private static function meant(string $value): string
    {
        return htmlspecialchars_decode($value, ENT_QUOTES | ENT_HTML5);
    }

    /** the random element id $prefix<id> replaced by $prefix . 'ID' everywhere */
    private static function fixedId(string $html, string $prefix): string
    {
        self::assertSame(1, preg_match('/id="?' . preg_quote($prefix, '/') . '([A-Za-z0-9]+)/', $html, $m), $html);
        return str_replace($m[1], 'ID', $html);
    }
}
