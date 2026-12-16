<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Math;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {math} often gets a value a visitor sent, so no expression may stop the page - a bad one gives an error text,
 * which {math} then prints as 0 - and only a calculation is ever run: numbers, operators, signs and groups.
 */
final class StringexpandMathTest extends TestCase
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

    /** @return iterable<string, array{string, string}> */
    public static function expressions(): iterable
    {
        yield 'sum'                    => ['1+2', '3'];
        yield 'decimal comma'          => ['1,5*2', '3'];
        yield 'exponent'               => ['1.5E3', '1500'];
        yield 'leading zero not octal' => ['0401', '401'];
        yield 'missing number at end'  => ['5+', '5'];
        yield 'letters'                => ['12 EUR', 'wrong characters'];
        yield 'two operators'          => ['5+*3', 'Math Parse Err: (5+*3)'];
        yield 'division by zero'       => ['1/0', 'Math Division by zero Err: (1/0)'];
        yield 'lone E'                 => ['E', 'Math Parse Err: (E)'];
        yield 'E as a function'        => ['E(1)', 'Math Parse Err: (E(1))'];
        yield 'groups side by side'    => ['(1)(2)', 'Math Parse Err: ((1)(2))'];
        yield 'number before a group'  => ['2(3)', 'Math Parse Err: (2(3))'];
        yield 'group before a number'  => ['(2)3', 'Math Parse Err: ((2)3)'];
        yield 'dot between groups'     => ['(1).(2)', 'Math Parse Err: ((1).(2))'];
        yield 'dot before a group'     => ['1.(2)', 'Math Parse Err: (1.(2))'];
        yield 'two dots'               => ['1..2', 'Math Parse Err: (1..2)'];
        yield 'two numbers with dots'  => ['1.2.3', 'Math Parse Err: (1.2.3)'];
        yield 'exponent, then a dot'   => ['1E3.5', 'Math Parse Err: (1E3.5)'];
        yield 'slash and star'         => ['5/*3', 'Math Parse Err: (5/*3)'];
        yield 'two slashes'            => ['5//3', 'Math Parse Err: (5//3)'];
        // what a calculation is made of stays as it was
        yield 'sign after an operator' => ['5*-3', '-15'];
        yield 'signs in a row'         => ['10-+3', '7'];
        yield 'minus before a group'   => ['3-(-5)', '8'];
        yield 'dot ends a number'      => ['5.-2', '3'];
        yield 'dot starts a number'    => ['.5+.5', '1'];
        yield 'exponent with a sign'   => ['1E+3-1E-1', '999.9'];
        yield 'modulo and bit operators' => ['(7%4)|(6&3)^1', '3'];
        yield 'logical and'            => ['5&&3', '1'];
        yield 'logical or'             => ['0||3', '1'];
        yield 'braces are parentheses' => ['{1+2}*3', '9'];
        yield 'nested groups'          => [str_repeat('(', 40) . '1+1' . str_repeat(')', 40), '2'];
        yield 'empty value between minuses' => ['10--3', '7'];
        yield 'empty value between stars'   => ['5**3', '15'];
        yield 'empty group'            => ['2+()', '2'];
    }

    #[DataProvider('expressions')]
    public function test_calculate_givesResultOrErrorText(string $exp, string $expected): void
    {
        self::assertSame($expected, (string) AA_Stringexpand_Math::calculate($exp));
    }
}
