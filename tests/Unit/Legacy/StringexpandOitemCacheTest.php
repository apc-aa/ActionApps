<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Item;
use AA_Stringexpand_Oitem;
use PHPUnit\Framework\TestCase;

/**
 * {oitem:<type>:<ids>:<format>} is cached by its parameters. A format reading {var:...} gives another
 * output with another value of the variable, so it must not be answered from that cache.
 */
final class StringexpandOitemCacheTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';
    }

    private static function key(array $params): string
    {
        return (string) (new AA_Stringexpand_Oitem([]))->additionalCacheParam($params);
    }

    public function test_format_with_var_is_never_cached(): void
    {
        $params = ['datovka', '7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d', '_#STATE___ {var:label}'];

        $this->assertNotSame('', self::key($params));
        $this->assertNotSame(self::key($params), self::key($params), 'another key with every call');
    }

    public function test_format_without_var_is_cached_by_its_parameters(): void
    {
        $this->assertSame('', self::key(['datovka', '7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d', '_#STATE___', '<br>']));
    }

    /** the ids are the second parameter - text there is no format */
    public function test_var_in_the_ids_does_not_switch_the_cache_off(): void
    {
        $this->assertSame('', self::key(['datovka', '{var:ids}', '_#STATE___']));
    }

    public function test_missing_format_is_cached(): void
    {
        $this->assertSame('', self::key(['datovka']));
        $this->assertSame('', self::key([]));
    }

    /** {item:<ids>} without a format - the same test of the format read a missing parameter */
    public function test_item_without_format_is_cached_without_a_warning(): void
    {
        $item = new AA_Stringexpand_Item([]);

        $this->assertSame('', $item->additionalCacheParam(['171055']));
        $this->assertSame('', $item->additionalCacheParam([]));
        $this->assertNotSame('', $item->additionalCacheParam(['171055', '{var:x}']));
    }
}
