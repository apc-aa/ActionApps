<?php

declare(strict_types=1);

namespace Tests\Unit\View;

use AA\View\ListCount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListCountTest extends TestCase
{
    public function test_known_isKnownAtOnce(): void
    {
        $count = ListCount::known(7);

        self::assertTrue($count->isKnown());
        self::assertSame(7, $count->get());
    }

    /** the whole query runs only when the count is asked, and once */
    public function test_later_countedOnceWhenFirstAsked(): void
    {
        $runs  = 0;
        $count = ListCount::later(static function () use (&$runs): int {
            ++$runs;
            return 12;
        });

        self::assertFalse($count->isKnown());
        self::assertSame(0, $runs);
        self::assertSame(12, $count->get());
        self::assertTrue($count->isKnown());
        self::assertSame(12, $count->get());
        self::assertSame(1, $runs);
    }

    /** code reading $GLOBALS['QueryIDsCount'] as a number gets the count */
    public function test_toString_countsAndGivesTheNumber(): void
    {
        $count = ListCount::later(static fn(): int => 5);

        self::assertSame('5', (string) $count);
        self::assertTrue($count->isKnown());
    }

    /** @return array<string, array{ListCount|int|string|null, string}> */
    public static function aliasTexts(): array
    {
        return [
            'number'        => [7, '7'],
            'zero'          => [0, ' 0'],
            'no count'      => [null, ' 0'],
            'empty'         => ['', ' 0'],
            'known'         => [ListCount::known(7), '7'],
            'known zero'    => [ListCount::known(0), ' 0'],
            'pending'       => [ListCount::later(static fn(): int => 3), '3'],
            'pending, zero' => [ListCount::later(static fn(): int => 0), ' 0'],
        ];
    }

    #[DataProvider('aliasTexts')]
    public function test_aliasText_zeroWithASpace(ListCount|int|string|null $count, string $text): void
    {
        self::assertSame($text, ListCount::aliasText($count));
    }
}
