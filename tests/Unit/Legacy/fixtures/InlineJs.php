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

    /** the random element id $prefix<id> replaced by $prefix . 'ID' everywhere */
    private static function fixedId(string $html, string $prefix): string
    {
        self::assertSame(1, preg_match('/id="?' . preg_quote($prefix, '/') . '([A-Za-z0-9]+)/', $html, $m), $html);
        return str_replace($m[1], 'ID', $html);
    }
}
