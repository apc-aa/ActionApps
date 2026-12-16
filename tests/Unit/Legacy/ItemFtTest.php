<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AA_Item::f_t() (include/item.php) with a modification - f_t:<text>:<modification> passes the text, or the
 * field when the text is empty, through the command of that name. One listed with no command behind it
 * must not stop the page.
 */
final class ItemFtTest extends TestCase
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

    /** @return iterable<string, array{string, string}> parameter, result */
    public static function modifications(): iterable
    {
        yield 'text, urlencode'  => ['a b:urlencode', 'a+b'];
        yield 'field, safe'      => [':safe', '&lt;b&gt;Brno&lt;/b&gt;'];
        yield 'field, striptags' => [':striptags', 'Brno'];
        yield 'no such command'  => ['a b:substitute', ''];
    }

    #[DataProvider('modifications')]
    public function test_f_t_modification(string $param, string $expected): void
    {
        $item = new AA_Item(['headline........' => [['value' => '<b>Brno</b>']]], []);

        self::assertSame($expected, $item->f_t('headline........', $param));
    }
}
