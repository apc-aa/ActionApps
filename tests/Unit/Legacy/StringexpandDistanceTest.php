<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Distance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {distance} gets coordinates from fields or from the request. A coordinate that is no number
 * counts as 0, as {math} prints it - it must not stop the page.
 */
final class StringexpandDistanceTest extends TestCase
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

    /** @return iterable<string, array{list<string>, string}> coordinates, meters */
    public static function coordinates(): iterable
    {
        yield 'Prague to Sumava'          => [['50.0898689', '14.4000936', '48.8940964', '13.8241719'], '139317'];
        yield 'decimal comma'             => [['50,0898689', '14,4000936', '48,8940964', '13,8241719'], '139317'];
        yield 'the same place'            => [['50', '14', '50', '14'], '0'];
        yield 'letters count as 0'        => [['N 0', '0', '0', '1'], '111194'];
        yield 'empty counts as 0'         => [['', '', '0', '1'], '111194'];
        yield 'math error counts as 0'    => [['1/0', '0', '0', '1'], '111194'];
    }

    /** @param list<string> $coordinates */
    #[DataProvider('coordinates')]
    public function test_expand_givesTheDistanceInMeters(array $coordinates, string $meters): void
    {
        self::assertSame($meters, (new AA_Stringexpand_Distance(null))->expand(...$coordinates));
    }
}
