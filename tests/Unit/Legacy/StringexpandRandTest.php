<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Rand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {rand:min:max} - bounds often computed ({rand:1:{count:…}}); a min above the max must not stop the page.
 */
final class StringexpandRandTest extends TestCase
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

    /** @return iterable<string, array{list<string>, int, int}> parameters, lowest and highest result */
    public static function bounds(): iterable
    {
        yield 'dice'               => [['1', '6'], 1, 6];
        yield 'one value'          => [['3', '3'], 3, 3];
        yield 'no bounds'          => [[], 0, 0];
        yield 'negative min alone' => [['-5'], -5, 0];
    }

    /** @param list<string> $params */
    #[DataProvider('bounds')]
    public function test_expand_givesANumberBetweenTheBounds(array $params, int $low, int $high): void
    {
        for ($i = 0; $i < 20; ++$i) {
            $rand = (new AA_Stringexpand_Rand(null))->expand(...$params);
            self::assertMatchesRegularExpression('/^-?\d+$/', $rand);
            self::assertGreaterThanOrEqual($low, (int) $rand);
            self::assertLessThanOrEqual($high, (int) $rand);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function minAboveMax(): iterable
    {
        yield 'swapped bounds' => [['10', '1']];
        yield 'no max'         => [['6']];
        yield 'empty max'      => [['6', '']];
    }

    /** @param list<string> $params */
    #[DataProvider('minAboveMax')]
    public function test_expand_minAboveMax_givesNothing(array $params): void
    {
        self::assertSame('', (new AA_Stringexpand_Rand(null))->expand(...$params));
    }
}
