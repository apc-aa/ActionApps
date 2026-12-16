<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {log:number:base} - a base with no logarithm (0 or below, 1, a text) gives nothing instead of stopping the page.
 */
final class StringexpandLogTest extends TestCase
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
    public static function logarithms(): iterable
    {
        yield 'decimal'        => [['100', '10'], '2'];
        yield 'binary'         => [['8', '2'], '3'];
        yield 'natural'        => [['1'], '0'];
        yield 'fraction base'  => [['4', '0.5'], '-2'];
        yield 'of zero'        => [['0'], '-INF'];
        yield 'of zero, base'  => [['0', '10'], '-INF'];
        yield 'base zero'      => [['5', '0'], ''];
        yield 'negative base'  => [['5', '-2'], ''];
        yield 'text base'      => [['5', 'abc'], ''];
        yield 'base one'       => [['5', '1'], ''];
    }

    /** @param list<string> $params */
    #[DataProvider('logarithms')]
    public function test_expand_givesTheLogarithm(array $params, string $expected): void
    {
        self::assertSame($expected, (new AA_Stringexpand_Log(null))->expand(...$params));
    }
}
