<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Item;
use AA_Items;
use AA_Stringexpand_Aggregate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {aggregate} over the items of a search - a search that finds nothing must not stop the page.
 * The items are in the request's cache and expand to a number of their own, so no database is asked.
 */
final class StringexpandAggregateTest extends TestCase
{
    private const VALUES = ['af000000000000000000000000000001' => '3', 'af000000000000000000000000000002' => '5,5'];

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

    protected function setUp(): void
    {
        AA_Items::singleton()->doInvalidate();
        foreach (self::VALUES as $id => $value) {
            AA_Items::singleton()->_store(new class ([
                'short_id........' => [['value' => (int) substr($id, -1)]],
                'unpacked_id.....' => [['value' => $id]],
            ], $value) extends AA_Item {
                public function __construct(array $content, private string $value)
                {
                    parent::__construct($content, []);
                }

                public function subst_alias($text): string
                {
                    return $this->value;
                }
            });
        }
    }

    protected function tearDown(): void
    {
        AA_Items::singleton()->doInvalidate();
    }

    /** @return iterable<string, array{string, string}> function, result */
    public static function overItems(): iterable
    {
        yield 'sum'   => ['sum', '8.5'];
        yield 'max'   => ['max', '5.5'];
        yield 'min'   => ['min', '3'];
        yield 'count' => ['count', '2'];
    }

    #[DataProvider('overItems')]
    public function test_expand_overItems(string $function, string $expected): void
    {
        self::assertSame($expected, (new AA_Stringexpand_Aggregate(null))->expand($function, implode('-', array_keys(self::VALUES)), '_#NUMBER__'));
    }

    /** @return iterable<string, array{string, string}> function, result */
    public static function overNothing(): iterable
    {
        yield 'sum'   => ['sum', '0'];
        yield 'max'   => ['max', ''];
        yield 'min'   => ['min', ''];
        yield 'avg'   => ['avg', ''];
        yield 'count' => ['count', '0'];
    }

    #[DataProvider('overNothing')]
    public function test_expand_overNoItem(string $function, string $expected): void
    {
        self::assertSame($expected, (new AA_Stringexpand_Aggregate(null))->expand($function, '', '_#NUMBER__'));
    }
}
