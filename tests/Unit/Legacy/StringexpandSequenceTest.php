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
        yield 'one value, longest step'    => [['num', '5', '5', '-9223372036854775808'], '[5]'];
        yield 'step beyond integers'       => [['num', '1', '3', '-99999999999999999999'], ''];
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

    /** @return iterable<string, array{list<string>, int}> parameters, number of values */
    public static function longRanges(): iterable
    {
        yield 'num at the cap'     => [['num', '1', '100000'], 100000];
        yield 'num over the cap'   => [['num', '1', '100001'], 0];
        yield 'step at the cap'    => [['num', '0', '999990', '10'], 100000];
        yield 'step over the cap'  => [['num', '0', '1000000', '10'], 0];
        yield 'huge num'           => [['num', '0', '99999999999'], 0];
        yield 'numbers as string'  => [['string', '1', '200000'], 0];
        yield 'infinite string'    => [['string', '1', '1e400'], 0];
        yield 'letter to a number' => [['string', 'a', '100000000'], 0];
        yield 'days of 300 years'  => [['day', '0', (string) (300 * 365 * 86400)], 0];
    }

    /** a range from a request must not exhaust the server - no list needs more than 100 000 values
     *  @param list<string> $params */
    #[DataProvider('longRanges')]
    public function test_expand_longRange_capped(array $params, int $count): void
    {
        $values = json_decode((new AA_Stringexpand_Sequence(null))->expand(...$params), true);

        self::assertSame($count, count($values ?? []));
    }

    public function test_expand_days(): void
    {
        $today = strtotime('today');
        $days  = json_decode((new AA_Stringexpand_Sequence(null))->expand('day', (string) $today, (string) strtotime('+2 days', $today)), true);

        self::assertSame([$today, strtotime('+1 day', $today), strtotime('+2 days', $today)], $days);
    }
}
