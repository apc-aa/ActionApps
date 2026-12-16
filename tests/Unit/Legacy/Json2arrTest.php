<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA;
use AA_Stringexpand_Str_replace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * json2arr() reads a parameter that is either one value or a JSON list of values. More than ten commands
 * ({conds}, {options}, {unique}, {mail}, ...) pass it text that often comes from the request.
 */
final class Json2arrTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        AA::$encoding = 'utf-8';
    }

    /** @return iterable<string, array{string, array<int, mixed>}> */
    public static function filtered(): iterable
    {
        yield 'single value'             => ['abc', ['abc']];
        yield 'single zero stays'        => ['0', ['0']];
        yield 'list'                     => ['["a","b"]', ['a', 'b']];
        yield 'empty parts leave'        => ['["a","","b"]', [0 => 'a', 2 => 'b']];
        yield 'zero in a list stays'     => ['["0",0,"a"]', ['0', 0, 'a']];
        yield 'numbers keep their type'  => ['[1,2.5]', [1, 2.5]];
        yield 'empty list'               => ['[]', []];
        yield 'empty list with a space'  => ['[ ]', []];
        yield 'null and false leave'     => ['[null,false,true,"a"]', [2 => true, 3 => 'a']];
    }

    /** @param array<int, mixed> $expected */
    #[DataProvider('filtered')]
    public function test_json2arr_valuesOfTheParameter(string $param, array $expected): void
    {
        self::assertSame($expected, json2arr($param));
    }

    public function test_json2arr_emptyTextIsNoValueAndNoWarning(): void
    {
        set_error_handler(static function (int $no, string $msg): never {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            self::assertSame([], json2arr(''));
            self::assertSame([''], json2arr('', true));
        } finally {
            restore_error_handler();
        }
    }

    /** @return iterable<string, array{string, array<int, mixed>}> */
    public static function nested(): iterable
    {
        yield 'list in a list'   => ['[[1]]', []];
        yield 'object in a list' => ['[{}]', []];
        yield 'mixed'            => ['["a",["b"],{"c":1},"d"]', [0 => 'a', 3 => 'd']];
    }

    /** @param array<int, mixed> $expected */
    #[DataProvider('nested')]
    public function test_json2arr_nestedPartsAreNoValues(string $param, array $expected): void
    {
        self::assertSame($expected, json2arr($param));
    }

    public function test_json2arr_unfilteredKeepsNestedParts(): void
    {
        self::assertSame([['k', 'v'], 'x', ''], json2arr('[["k","v"],"x",""]', true));
    }

    /** @return iterable<string, array{string}> */
    public static function notJson(): iterable
    {
        yield 'bracket and text' => ['[x:1'];
        yield 'tag in brackets'  => ['[video] Title'];
        yield 'broken list'      => ['["a",'];
    }

    #[DataProvider('notJson')]
    public function test_json2arr_textStartingWithBracketThatIsNoJsonIsOneValue(string $param): void
    {
        self::assertSame([$param], json2arr($param));
        self::assertSame([$param], json2arr($param, true));
    }

    public function test_strReplace_emptyReplacementGivesNoWarning(): void
    {
        set_error_handler(static function (int $no, string $msg): never {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            self::assertSame('a c', (new AA_Stringexpand_Str_replace([]))->expand('b', '', 'ab c'));
            self::assertSame('xy c', (new AA_Stringexpand_Str_replace([]))->expand('["a","b"]', '["x","y"]', 'ab c'));
        } finally {
            restore_error_handler();
        }
    }
}
