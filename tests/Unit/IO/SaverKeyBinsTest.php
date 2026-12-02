<?php

declare(strict_types=1);

// The store path (item_content → locsess) needs the constants include/config.php
// normally provides. Safe test values, defined before the first legacy class loads.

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

namespace Tests\Unit\IO {

    use AA;
    use AA_Set;
    use ItemContent;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\IO\Fixtures\ArrayGrabber;
    use Tests\Unit\IO\Fixtures\RecordingSaver;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;
    use zids;

    /**
     * The bins the key of an incoming item looks for a stored item in. The lookup and the store
     * are recorded, nothing is written.
     *
     * Each test in its own process: ItemContent loads include/locsess.php, whose getDB()
     * collides with the stub tests/Unit/IO/DB loads when that directory runs first.
     */
    #[RunTestsInSeparateProcesses]
    final class SaverKeyBinsTest extends TestCase
    {
        private const SLICE = '5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a';

        private ?string $slice_id_before = null;

        protected function setUp(): void
        {
            // the warnings are locsess.php missing the web request and config of a real install
            set_error_handler(static fn() => true, E_WARNING | E_DEPRECATED);
            try {
                require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            } finally {
                restore_error_handler();
            }
            require_once __DIR__ . '/fixtures/ArrayGrabber.php';
            require_once __DIR__ . '/fixtures/RecordingSaver.php';
            new FakeSlice(self::SLICE);
            RecordingDb::reset();
            $GLOBALS['spareDBs']       = [new RecordingDb()];
            $GLOBALS['permission_uid'] = '';
            $GLOBALS['permission_to']  = ['aa' => [AA_ID => ''], 'slice' => [self::SLICE => PS_EDIT_ALL_ITEMS]];
            $this->slice_id_before     = AA::$slice_id;
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            unset($GLOBALS['permission_uid'], $GLOBALS['permission_to']);
            AA::$slice_id = $this->slice_id_before;
            RecordingDb::reset();
        }

        /** a saver of one item keyed by relation........ that records the bins of each key lookup */
        private function saver(): RecordingSaver
        {
            $item = new ItemContent();
            $item->setItemID('1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a');
            $item->setValue('relation........', 'known');
            return new class (new ArrayGrabber([$item]), null, self::SLICE, 'update/insert', '["relation........"]') extends RecordingSaver {
                /** @var list<int> */
                public array $bins = [];

                protected function findByKey(AA_Set $set): zids
                {
                    $this->bins[] = $set->getBins();
                    return parent::findByKey($set);
                }
            };
        }

        public function test_keyLookup_default_searchesActiveBinOnly(): void
        {
            $saver = $this->saver();
            $saver->setImportMode()->run(false);
            $this->assertSame([AA_BIN_ACTIVE], $saver->bins);
        }

        public function test_setKeyBins_passesBinsToTheKeySet(): void
        {
            $saver = $this->saver();
            $saver->setImportMode()->setKeyBins(AA_BIN_ALL)->run(false);
            $this->assertSame([AA_BIN_ALL], $saver->bins);
        }

        #[DataProvider('outOfRange')]
        public function test_setKeyBins_refusesAMaskOutOfRange(int $bins): void
        {
            $this->expectException(\InvalidArgumentException::class);
            $this->saver()->setKeyBins($bins);
        }

        /** @return array<string, array{int}> */
        public static function outOfRange(): array
        {
            return ['no bin' => [0], 'past the last bin' => [32]];
        }
    }
}
