<?php

declare(strict_types=1);

namespace AA\Stringexpand;

/**
 * Splitting of a template text into its parameters before it is expanded - the definitions stored in
 * fields and settings ("seo:<source>:<lock>"), where a parameter may itself be an expression.
 */
final class Params
{
    /** one balanced {...} at the offset - the bracket the expansion treats as one parameter */
    public const BRACKET = '/\G(\{(?:[^{}]++|(?1))*+\})/';

    /**
     * Splits the text on ':' where ParamExplode() splits it (not '#:', nor the colon of 'http://' and
     * 'https://'), but only outside {...}: the colons of an expression belong to the expression.
     * The parts keep the text as written ('#:' stays), so each of them can be expanded later.
     * An unclosed '{' is an ordinary character, as the expansion leaves it. AA_Stringexpander::expandCondition()
     * scans the same way, but needs more than the parts.
     * @param int $limit  at most this many parts, the last one holds the rest (as explode() does)
     * @return list<string>
     */
    public static function split(string $text, int $limit = PHP_INT_MAX): array
    {
        $parts = [];
        $begin = 0;
        for ($i = strcspn($text, '{:'); isset($text[$i]) && (count($parts) < $limit - 1); $i += strcspn($text, '{:', $i)) {
            if ($text[$i] === '{') {
                $i += preg_match(self::BRACKET, $text, $match, 0, $i) ? strlen($match[1]) : 1;
                continue;
            }
            $escaped = ($i > 0) && ($text[$i - 1] === '#');
            $url     = (substr($text, $i + 1, 2) === '//') && ((substr($text, max(0, $i - 2), 2) === 'tp') || (substr($text, max(0, $i - 3), 3) === 'tps'));
            if (!$escaped && !$url) {
                $parts[] = substr($text, $begin, $i - $begin);
                $begin   = $i + 1;
            }
            ++$i;
        }
        $parts[] = substr($text, $begin);
        return $parts;
    }
}
