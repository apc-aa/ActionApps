<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Sequence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {sequence} lists values from min to max; the bounds are often computed ({date:Y}), so a step
 * longer than the range must not stop the page.
 */
final class StringexpandSequenceTest extends TestCase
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
    public static function sequences(): iterable
    {
        yield 'years'                      => [['num', '1998', '2001'], '[1998,1999,2000,2001]'];
        yield 'descending'                 => [['num', '2001', '1998'], '[2001,2000,1999,1998]'];
        yield 'step'                       => [['num', '1', '10', '3'], '[1,4,7,10]'];
        yield 'step down'                  => [['num', '10', '1', '3'], '[10,7,4,1]'];
        yield 'own delimiter'              => [['num', '1', '3', '', '-'], '1-2-3'];
        yield 'one value'                  => [['num', '5', '5', '10'], '[5]'];
        yield 'step longer than the range' => [['num', '2020', '2026', '10'], ''];
        yield 'longer step down'           => [['num', '2026', '2020', '10'], ''];
        yield 'step equal to the range'    => [['num', '2020', '2030', '10'], '[2020,2030]'];
        yield 'negative bound'             => [['num', '-2', '3'], ''];
        yield 'letters'                    => [['string', 'A', 'D'], '["A","B","C","D"]'];
        yield 'unknown type'               => [['abc', '1', '3'], ''];
    }

    /** @param list<string> $params */
    #[DataProvider('sequences')]
    public function test_expand_listsTheValues(array $params, string $expected): void
    {
        self::assertSame($expected, (new AA_Stringexpand_Sequence(null))->expand(...$params));
    }

    public function test_expand_days(): void
    {
        $today = strtotime('today');
        $days  = json_decode((new AA_Stringexpand_Sequence(null))->expand('day', (string) $today, (string) strtotime('+2 days', $today)), true);

        self::assertSame([$today, strtotime('+1 day', $today), strtotime('+2 days', $today)], $days);
    }
}
