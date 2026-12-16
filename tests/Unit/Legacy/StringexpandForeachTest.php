<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Foreach;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {foreach:values:text:delimiter} - with "json" the values are a list, or a list of lists; any other JSON
 * (a text, a number, a list mixing values and lists) gives nothing instead of stopping the page.
 */
final class StringexpandForeachTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/stringexpand.php';
        } finally {
            restore_error_handler();
        }
    }

    /** @return iterable<string, array{list<string>, string}> parameters, result */
    public static function loops(): iterable
    {
        yield 'dashes'                    => [['a-b', '<_#1>'], '<a><b>'];
        yield 'loop alias, own delimiter' => [['a,b', '<_#loop>', ',', ' '], '<a> <b>'];
        yield 'json list'                 => [['["a","b"]', '<_#1>', 'json'], '<a><b>'];
        yield 'named list'                => [['{"x":["a","b"]}', '<_#x>', 'json'], '<a><b>'];
        yield 'list of lists'             => [['[["X1","X2"],["Y1"]]', '<_#loop0,_#loop1>', 'json'], '<X1,Y1><X2,Y1>'];
        yield 'flat object'               => [['{"a":"x","b":"y"}', '<_#a|_#b>', 'json'], '<x|_#b><y|_#b>'];
        yield 'not json'                  => [['abc', '<_#1>', 'json'], ''];
        yield 'json text'                 => [['"abc"', '<_#1>', 'json'], ''];
        yield 'json number'               => [['5', '<_#1>', 'json'], ''];
        yield 'json true'                 => [['true', '<_#1>', 'json'], ''];
        yield 'value, then a list'        => [['["a",["b"]]', '<_#1>', 'json'], ''];
        yield 'list, then a value'        => [['[["a"],"b"]', '<_#loop0>', 'json'], ''];
        yield 'list in a list of lists'   => [['[["a",["b"]]]', '<_#loop0>', 'json'], ''];
    }

    /** @param list<string> $params */
    #[DataProvider('loops')]
    public function test_expand_fillsTheTextForEachValue(array $params, string $expected): void
    {
        self::assertSame($expected, (new AA_Stringexpand_Foreach(null))->expand(...$params));
    }
}
