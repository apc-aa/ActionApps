<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Str_repeat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {str_repeat:text:count} - the count is often computed; one below zero must not stop the page,
 * and a result too long for any page gives nothing instead of exhausting the memory.
 */
final class StringexpandStr_repeatTest extends TestCase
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
    public static function counts(): iterable
    {
        yield 'three stars'     => [['*', '3'], '***'];
        yield 'zero'            => [['*', '0'], ''];
        yield 'no count'        => [['*'], ''];
        yield 'letters'         => [['*', 'x'], ''];
        yield 'negative'        => [['*', '-1'], ''];
        yield 'nothing to copy' => [['', '5'], ''];
        yield 'too long'        => [['ab', '600000'], ''];
        yield 'huge count'      => [['a', (string) PHP_INT_MAX], ''];
    }

    /** @param list<string> $params */
    #[DataProvider('counts')]
    public function test_expand_repeatsTheText(array $params, string $expected): void
    {
        self::assertSame($expected, (new AA_Stringexpand_Str_repeat(null))->expand(...$params));
    }

    public function test_expand_megabyteOfText_isRepeated(): void
    {
        self::assertSame(1048576, strlen((new AA_Stringexpand_Str_repeat(null))->expand('ab', '524288')));
    }
}
