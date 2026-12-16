<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Stringexpand_Oids;
use AA_Stringexpand_Oitem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

/**
 * {oids:<type>} and {oitem:<type>:…} work on an allowed object type only; with no type (written {oids})
 * or an unknown one they give nothing - without asking the database, and without stopping the page.
 */
final class StringexpandOidsTest extends TestCase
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

    /** @return iterable<string, array{?string, string}> type written, class */
    public static function types(): iterable
    {
        yield 'datovka'      => ['datovka', 'Datovka'];
        yield 'any case'     => [' Datovka ', 'Datovka'];
        yield 'unknown type' => ['item', ''];
        yield 'empty'        => ['', ''];
        yield 'none'         => [null, ''];
    }

    #[DataProvider('types')]
    public function test_getClassForType_givesTheAllowedClass(?string $type, string $class): void
    {
        self::assertSame($class, AA_Stringexpand_Oids::getClassForType($type));
    }

    public function test_oids_noType_givesNothing(): void
    {
        self::assertSame('', (new AA_Stringexpand_Oids(null))->expand());
        self::assertSame('', (new AA_Stringexpand_Oids(null))->expand(''));
    }

    public function test_oitem_noType_givesNothing(): void
    {
        self::assertSame('', (new AA_Stringexpand_Oitem(null))->expand());
        self::assertSame('', (new AA_Stringexpand_Oitem(null))->expand('', '7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d', '_#AA_ID___'));
    }

    /** @return iterable<string, array{string}> the modules parameter */
    public static function noModules(): iterable
    {
        yield 'no context'    => [''];
        yield 'dash'          => ['-'];
        yield 'zero'          => ['0'];
        yield 'leading space' => [' all'];
        yield 'no id'         => ['my slice'];
    }

    /** no module to look in: nothing is found - and nothing of the other modules */
    #[DataProvider('noModules')]
    public function test_oids_noModuleToLookIn_givesNothingAndAsksNothing(string $modules): void
    {
        RecordingDb::reset();
        $GLOBALS['spareDBs'] = [new RecordingDb()];
        $slice_id = \AA::$slice_id;
        $site_id  = \AA::$site_id;
        [\AA::$slice_id, \AA::$site_id] = [null, null];
        try {
            self::assertSame('', (new AA_Stringexpand_Oids(null))->expand('datovka', $modules));
            self::assertSame([], RecordingDb::$log);
        } finally {
            [\AA::$slice_id, \AA::$site_id] = [$slice_id, $site_id];
            $GLOBALS['spareDBs'] = [];
            RecordingDb::reset();
        }
    }
}
