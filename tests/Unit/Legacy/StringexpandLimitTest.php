<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Limit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {limit} cuts a part of a list. A delimiter written as an empty last parameter must not stop the page.
 */
final class StringexpandLimitTest extends TestCase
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
    public static function lists(): iterable
    {
        yield 'first'                   => [['a-b-c', '0', '1'], 'a'];
        yield 'to the end'              => [['a-b-c', '1'], 'b-c'];
        yield 'last, negative offset'   => [['a-b-c', '-1'], 'c'];
        yield 'own delimiter'           => [['a, b, c', '1', '1', ', '], 'b'];
        yield 'zero is a delimiter'     => [['a0b0c', '0', '2', '0'], 'a0b'];
        yield 'empty delimiter is dash' => [['a-b-c', '0', '1', ''], 'a'];
        yield 'empty list'              => [['', '0', '1', ''], ''];
    }

    /** @param list<string> $params */
    #[DataProvider('lists')]
    public function test_expand_givesThePartOfTheList(array $params, string $expected): void
    {
        self::assertSame($expected, (new AA_Stringexpand_Limit(null))->expand(...$params));
    }
}
