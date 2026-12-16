<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA_Item;
use AA_Items;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;
use zids;

/**
 * AA_Items::getItems() takes ids from templates and relation fields, which keep the id of an item
 * deleted since. Such an id has no item - the others must still come, in the order asked.
 * The items are in the request's cache; the database (a RecordingDb) knows no other item.
 */
final class ItemsGetItemsTest extends TestCase
{
    private const A       = 'af000000000000000000000000000001';
    private const B       = 'af000000000000000000000000000002';
    private const DELETED = 'af000000000000000000000000000009';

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

    protected function setUp(): void
    {
        RecordingDb::reset();
        $GLOBALS['spareDBs'] = [new RecordingDb()];
        AA_Items::singleton()->doInvalidate();
        foreach ([self::A, self::B] as $id) {
            AA_Items::singleton()->_store(new AA_Item([
                'short_id........' => [['value' => (int) substr($id, -1)]],
                'unpacked_id.....' => [['value' => $id]],
            ], []));
        }
    }

    protected function tearDown(): void
    {
        AA_Items::singleton()->doInvalidate();
        RecordingDb::reset();
        $GLOBALS['spareDBs'] = [];
    }

    public function test_getItems_givesTheItemsInTheOrderAsked(): void
    {
        self::assertSame([self::B, self::A], array_keys(AA_Items::getItems(new zids([self::B, self::A], 'l'))));
    }

    public function test_getItems_deletedId_isSkipped(): void
    {
        $items = AA_Items::getItems(new zids([self::B, self::DELETED, self::A], 'l'));

        self::assertSame([self::B, self::A], array_keys($items));
        self::assertSame(self::A, $items[self::A]->getItemId());
    }

    public function test_getItems_onlyDeletedIds_givesNoItem(): void
    {
        self::assertSame([], AA_Items::getItems(new zids([self::DELETED], 'l')));
    }
}
