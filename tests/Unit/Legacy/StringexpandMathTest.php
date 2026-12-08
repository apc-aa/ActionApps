<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Math;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {math} often gets a value a visitor sent, so no expression may stop the page - a bad one gives an error text,
 * which {math} then prints as 0.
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
        yield 'lone E'                 => ['E', 'Math Err: (E)'];
        yield 'E as a function'        => ['E(1)', 'Math Err: (E(1))'];
        yield 'groups side by side'    => ['(1)(2)', 'Math Err: ((1)(2))'];
    }

    #[DataProvider('expressions')]
    public function test_calculate_givesResultOrErrorText(string $exp, string $expected): void
    {
        self::assertSame($expected, (string) AA_Stringexpand_Math::calculate($exp));
    }
}
