<?php

declare(strict_types=1);

// the queue and AA_Slice need the constants include/config.php gives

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
        'AA_ID'           => '0123456789abcdef0123456789abcdef',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Manageraction {

    use AA;
    use AA\Manager;
    use AA\Manageraction\History_Purge;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use zids;

    /**
     * The History page of a slice: says how the slice keeps its history, and where it stores none, how
     * much of the older one is left - which only the slice's administrator may delete, and only then.
     */
    final class HistoryPurgeTest extends TestCase
    {
        private const SLICE = '5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a';
        private const URL   = '/aa/admin/se_history.php';

        private FakeSlice $slice;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../../../include/constants.php';
            require_once __DIR__ . '/../../../include/util.php';
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
        }

        protected function setUp(): void
        {
            TableDb::reset();
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb(), new TableDb()];
            $this->slice         = new FakeSlice(self::SLICE);
            AA::$module_id       = self::SLICE;
            self::perms(PS_EDIT);
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            unset($GLOBALS['permission_uid'], $GLOBALS['permission_to']);
            AA::$module_id = null;
        }

        public function test_about_ofASliceKeepingAll_saysNothing(): void
        {
            $this->slice->historylog = 'ALL';
            self::history(3);

            $this->assertSame('', History_Purge::about(self::SLICE, 'PurgeHistory', self::URL));
        }

        public function test_about_ofASliceKeepingDays_saysTheDays(): void
        {
            $this->slice->historylog = '30';

            $about = History_Purge::about(self::SLICE, 'PurgeHistory', self::URL);

            $this->assertStringContainsString('30', $about);
            $this->assertStringNotContainsString('<button', $about);
        }

        public function test_about_ofASliceStoringNone_offersToDeleteWhatIsLeft(): void
        {
            $this->slice->historylog = '0';
            self::history(3);

            $about = History_Purge::about(self::SLICE, 'PurgeHistory', self::URL);

            $this->assertStringContainsString(' 3 ', $about);
            $this->assertStringContainsString('<button type="button" class="aa-button" data-aa-switch="PurgeHistory" data-aa-url="' . self::URL . '"', $about);
            $this->assertStringContainsString('data-aa-confirm="', $about);
        }

        public function test_about_withoutTheRight_hasNoButton(): void
        {
            $this->slice->historylog = '0';
            self::history(3);
            self::perms(PS_HISTORY);

            $about = History_Purge::about(self::SLICE, 'PurgeHistory', self::URL);

            $this->assertStringContainsString(' 3 ', $about);
            $this->assertStringNotContainsString('<button', $about);
        }

        public function test_about_withNothingLeft_hasNoButton(): void
        {
            $this->slice->historylog = '0';

            $this->assertStringNotContainsString('<button', History_Purge::about(self::SLICE, 'PurgeHistory', self::URL));
        }

        public function test_perform_queuesTheDeleting_andThePageSaysSo(): void
        {
            $this->slice->historylog = '0';
            self::history(3);

            $this->assertFalse(self::perform());

            $queued = TableDb::rows('toexecute');
            $this->assertCount(1, $queued);
            $this->assertSame('HistoryPrune_' . self::SLICE, $queued[0]['selector']);
            $this->assertStringNotContainsString('<button', History_Purge::about(self::SLICE, 'PurgeHistory', self::URL));
            $this->assertFalse(self::perform());
            $this->assertCount(1, TableDb::rows('toexecute'), 'a second click adds no second task');
        }

        public function test_perform_onASliceStoringHistory_isRefused(): void
        {
            $this->slice->historylog = '30';

            $this->assertIsString(self::perform());
            $this->assertSame([], TableDb::rows('toexecute'));
        }

        public function test_isPerm4Action_needsTheRightToChangeTheSlice(): void
        {
            $manager = (new \ReflectionClass(Manager::class))->newInstanceWithoutConstructor();

            $this->assertTrue((new History_Purge('PurgeHistory'))->isPerm4Action($manager));
            self::perms(PS_HISTORY);
            $this->assertFalse((new History_Purge('PurgeHistory'))->isPerm4Action($manager));
        }

        /** @return list<array{int, int}> */
        public static function estimates(): array
        {
            return [[0, 0], [7, 7], [99, 99], [100, 100], [149, 150], [1234, 1200], [22_456_789, 22_000_000], [999_999, 1_000_000]];
        }

        #[DataProvider('estimates')]
        public function test_rounded_keepsTwoDigits(int $number, int $rounded): void
        {
            $this->assertSame($rounded, History_Purge::rounded($number));
        }

        // ---------------------------------------------------------------- helpers

        private static function perform(): string|false
        {
            $manager = (new \ReflectionClass(Manager::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(Manager::class, 'module_id'))->setValue($manager, self::SLICE);
            return (new History_Purge('PurgeHistory'))->perform($manager, new zids(), null);
        }

        private static function perms(string $letters): void
        {
            $GLOBALS['permission_uid'] = AuthGetUid();
            $GLOBALS['permission_to']  = ['aa' => [AA_ID => ''], 'slice' => [self::SLICE => $letters]];
        }

        /** one item of the slice with $changes changes in its history */
        private static function history(int $changes): void
        {
            $item = string2id('item');
            TableDb::$tables['item'][] = ['id' => pack_id($item), 'slice_id' => self::SLICE, 'status_code' => 1];
            for ($i = 0; $i < $changes; ++$i) {
                TableDb::$tables['change'][] = ['id' => "c$i", 'time' => 1_500_000_000 + $i, 'user' => 'u', 'type' => 'h', 'resource_id' => $item];
            }
        }
    }
}
