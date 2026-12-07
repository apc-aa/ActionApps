<?php

declare(strict_types=1);

/**
 * ItemContent::storeSwitches() - what storeItem() does besides writing the item (cache, feeding,
 * events, the date of the last edit), from its mode and flags. No database is involved.
 */

namespace {
    foreach ([
        'AA_INSTAL_URL'   => 'http://localhost/aa/',
        'AA_INSTAL_PATH'  => '/aa/',
        'IMG_UPLOAD_PATH' => sys_get_temp_dir() . '/',
        'AA_BASE_PATH'    => dirname(__DIR__, 3) . '/',
        'PERM_LIB'        => 'sql',
        'DB_HOST'         => 'localhost',
        'DB_NAME'         => 'aa_test',
        'DB_USER'         => 'aa',
        'DB_PASSWORD'     => '',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use ItemContent;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    final class ItemContentStoreSwitchesTest extends TestCase
    {
        public static function setUpBeforeClass(): void
        {
            // the legacy boot item_content.php needs, without a database
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        }

        private const MODES = ['update', 'update_filled', 'update/insert', 'add', 'overwrite', 'insert', 'insert_new', 'insert_if_new', 'insert_as_new', 'whatever'];

        /** @return array<string, array{string}> */
        public static function nonSilentModes(): array
        {
            return array_combine(self::MODES, array_map(static fn(string $m): array => [$m], self::MODES));
        }

        /** without flags every mode but update_silent invalidates, feeds and fires the events */
        #[DataProvider('nonSilentModes')]
        public function test_storeSwitches_noFlags_allOn(string $mode): void
        {
            self::assertSame(
                ['silent' => false, 'invalidatecache' => true, 'feed' => true, 'throw_events' => true, 'allow_last_edit' => false, 'keep_last_edit' => false, 'given_post_date' => false],
                ItemContent::storeSwitches($mode, []),
            );
        }

        public function test_storeSwitches_updateSilentNoFlags_allOff(): void
        {
            self::assertSame(
                ['silent' => true, 'invalidatecache' => false, 'feed' => false, 'throw_events' => false, 'allow_last_edit' => false, 'keep_last_edit' => false, 'given_post_date' => false],
                ItemContent::storeSwitches('update_silent', []),
            );
        }

        /** the flags given win over the defaults of the mode, either way */
        #[DataProvider('nonSilentModes')]
        public function test_storeSwitches_givenFlags_win(string $mode): void
        {
            self::assertSame(
                ['silent' => false, 'invalidatecache' => false, 'feed' => true, 'throw_events' => false, 'allow_last_edit' => false, 'keep_last_edit' => false, 'given_post_date' => false],
                ItemContent::storeSwitches($mode, [false, true, false, true]),
            );
            self::assertSame(
                ['silent' => true, 'invalidatecache' => true, 'feed' => false, 'throw_events' => true, 'allow_last_edit' => false, 'keep_last_edit' => false, 'given_post_date' => false],
                ItemContent::storeSwitches('update_silent', [true, false, true, false]),
            );
        }

        /** a flag of null is not given: the default of the mode */
        public function test_storeSwitches_nullFlag_isTheDefault(): void
        {
            self::assertSame(
                ['silent' => false, 'invalidatecache' => true, 'feed' => false, 'throw_events' => true, 'allow_last_edit' => false, 'keep_last_edit' => false, 'given_post_date' => false],
                ItemContent::storeSwitches('update', [null, false, null, false]),
            );
        }

        /** allow_last_edit works in update_silent only */
        public function test_storeSwitches_allowLastEdit_inUpdateSilentOnly(): void
        {
            self::assertTrue(ItemContent::storeSwitches('update_silent', [false, false, false, true])['allow_last_edit']);
            self::assertFalse(ItemContent::storeSwitches('update', [false, false, false, true])['allow_last_edit']);
            self::assertSame(ItemContent::FLAG_JUST_STORE, [false, false, false, false]);
        }

        /** the fifth flag keeps the date and the author of the last edit in a plain update - the computed
         *  fields are computed, unlike in update_silent */
        public function test_storeSwitches_keepLastEdit_inUpdate(): void
        {
            $switches = ItemContent::storeSwitches('update', [false, false, false, false, true]);
            self::assertTrue($switches['keep_last_edit']);
            self::assertFalse($switches['silent']);
            self::assertFalse(ItemContent::storeSwitches('update', [false, false, false])['keep_last_edit']);
            self::assertFalse(ItemContent::storeSwitches('update', [])['keep_last_edit']);
        }

        /** the sixth flag stores the given date of posting, in any mode */
        public function test_storeSwitches_givenPostDate_bySixthFlag(): void
        {
            self::assertTrue(ItemContent::storeSwitches('update', [false, null, null, null, null, true])['given_post_date']);
            self::assertTrue(ItemContent::storeSwitches('update_silent', [false, false, false, false, true, true])['given_post_date']);
            self::assertFalse(ItemContent::storeSwitches('update', [false, false, false, false, true])['given_post_date']);
        }

        /** the fourth flag stays what it was - allow_last_edit, in update_silent only - whatever the fifth */
        public function test_storeSwitches_index3_staysAllowLastEdit(): void
        {
            self::assertTrue(ItemContent::storeSwitches('update_silent', [false, false, false, true])['allow_last_edit']);
            self::assertFalse(ItemContent::storeSwitches('update_silent', [false, false, false, true])['keep_last_edit']);
            self::assertFalse(ItemContent::storeSwitches('update', [false, false, false, true, true])['allow_last_edit']);
            self::assertFalse(ItemContent::storeSwitches('update_silent', [false, false, false, false, true])['allow_last_edit']);
        }

        /** fewer than four flags: the ones given count, the rest are the defaults */
        #[DataProvider('nonSilentModes')]
        public function test_storeSwitches_shortFlags_restAreDefaults(string $mode): void
        {
            self::assertSame(
                ['silent' => false, 'invalidatecache' => false, 'feed' => true, 'throw_events' => true, 'allow_last_edit' => false, 'keep_last_edit' => false, 'given_post_date' => false],
                ItemContent::storeSwitches($mode, [false]),
            );
            self::assertSame(
                ['silent' => true, 'invalidatecache' => true, 'feed' => false, 'throw_events' => false, 'allow_last_edit' => false, 'keep_last_edit' => false, 'given_post_date' => false],
                ItemContent::storeSwitches('update_silent', [true]),
            );
        }

        /** the old CSV import passes three flags - no warning about the fourth */
        public function test_storeSwitches_threeFlags_noWarning(): void
        {
            $warnings = [];
            set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
                $warnings[] = $msg;
                return true;
            });
            try {
                $switches = ItemContent::storeSwitches('update_silent', [false, false, false]);
            } finally {
                restore_error_handler();
            }
            self::assertSame([], $warnings);
            self::assertFalse($switches['allow_last_edit']);
        }
    }
}
