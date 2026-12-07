<?php

declare(strict_types=1);

/**
 * What the copy of AA_Unalias_Callback in tests/Unit/Legacy/UnaliasCallbackTest.php calls in place of
 * the helpers and the command classes of include/stringexpand.php.
 */
// keeps its name - the definition in include/util.php, if loaded, does the same job
if (!function_exists('aa_substr')) {
    function aa_substr($text, $start, $len = null): string
    {
        return \AA\Util\Txt::substr($text, $start, $len);
    }
}

function aa_test_unalias_quote_colons($text)
{
    return 'quoted(' . $text . ')';
}

function aa_test_unalias_class_name($name, $mask)
{
    return $mask . ucwords(strtolower($name));
}

function aa_test_unalias_dequote($text)
{
    return $text;
}

function aa_test_unalias_explode($text)
{
    return explode(':', $text);
}

function aa_test_unalias_loop($out, $item)
{
    return 'loop(' . $out . ')';
}

function aa_test_unalias_strexpand($class_name, array $params = [])
{
    \Tests\Unit\Legacy\UnaliasCallbackTest::$expanded[] = [$class_name, $params];
    return 'expanded';
}

/** an old function of a custom setup - the command {unaliascallbackprobe} */
function stringexpand_unaliascallbackprobe(string ...$args): string
{
    return 'old(' . implode(',', $args) . ')';
}

class AA_Test_Stringexpand_Now
{
    public const OTHER_FORMS = [''];

    public static function parseParam(string $params, string $delimiter = ':'): array
    {
        return ($params === '') ? [] : explode($delimiter, $params);
    }
}

/** a command written with a parenthesis, too */
class AA_Test_Stringexpand_Par extends AA_Test_Stringexpand_Now
{
    public const OTHER_FORMS = ['', '('];
}
