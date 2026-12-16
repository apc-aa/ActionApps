<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Set;
use AA_Stringexpand_Conds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {conds} turns a value - often one a visitor sent - into the value part of a d- condition, so that the value
 * cannot split the condition string and turn the condition into another one or off.
 */
final class StringexpandCondsTest extends TestCase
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

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function joined(): iterable
    {
        yield 'url mode quotes and encodes'   => [['My cat'], '', '%22My%20cat%22'];
        yield 'mode 1 quotes, joins by OR'     => [['sky', 'ice'], '1', '"sky" OR "ice"'];
        yield 'mode 1 doubles dashes'          => [['a-b'], '1', '"a--b"'];
        yield 'mode == keeps the value'        => [['Green Corner'], '==', 'Green Corner'];
        yield 'mode == doubles dashes'         => [['a-b'], '==', 'a--b'];
        yield 'mode == leading dash is spaced' => [['-x'], '==', ' --x'];
        yield 'mode 1 leading dash is quoted'  => [['-x'], '1', '"--x"'];
        yield 'mode == keeps zero'             => [['0'], '==', '0'];
        yield 'mode 1 keeps zero'              => [['0'], '1', '"0"'];
        yield 'url mode keeps zero'            => [['0'], '', '%220%22'];
        yield 'zero among values'              => [['a', '0', ''], '1', '"a" OR "0"'];
        yield 'only empty values: the default' => [['', ''], '1', 'AA_NeVeRtRuE'];
    }

    /** @param list<string> $values */
    #[DataProvider('joined')]
    public function test_joinArray_valuesForTheMode(array $values, string $mode, string $expected): void
    {
        self::assertSame($expected, AA_Stringexpand_Conds::_joinArray($values, $mode));
    }

    /** @return iterable<string, array{string}> */
    public static function visitorValues(): iterable
    {
        yield 'plain'          => ['Gamma'];
        yield 'inner dash'     => ['news-2026'];
        yield 'leading dash'   => ['-x'];
        yield 'double dash'    => ['--x'];
        yield 'dash condition' => ['-integer.........->-500'];
        yield 'zero'           => ['0'];
    }

    #[DataProvider('visitorValues')]
    public function test_joinArray_theValueStaysOneConditionWithTheNextOneKept(string $value): void
    {
        $set = new AA_Set();
        $set->_parseViewConds('d-headline........-==-' . AA_Stringexpand_Conds::_joinArray([$value], '==')
            . '-category........-==-News');

        self::assertSame(
            [
                ['value' => $value, 'operator' => '==', 'headline........' => 1],
                ['value' => 'News', 'operator' => '==', 'category........' => 1],
            ],
            $set->getConds(),
        );
    }
}
