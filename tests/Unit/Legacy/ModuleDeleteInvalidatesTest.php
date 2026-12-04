<?php

declare(strict_types=1);

// include/slice.class.php comes with include/locsess.php (loaded by the RecordingDb fixture),
// which needs the constants include/config.php normally provides. Safe test values, defined first.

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

    use AA;
    use AA\Cache\PageCache;
    use AA_Module;
    use AA_Perm;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * AA_Module::deleteModules() drops the cached pages of the deleted module - after its rows are
     * gone: a page rendered between an earlier invalidation and the delete would be stored with the
     * module's tag and nothing would ever invalidate it again.
     */
    final class ModuleDeleteInvalidatesTest extends TestCase
    {
        private const MODULE = 'd0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0';

        /** @var list<array{mixed, int}> invalidateFor() calls: the tags and the statements sent before it */
        public static array $invalidated = [];

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        }

        private ?AA_Perm $perm = null;
        private ?PageCache $pagecache = null;

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            self::$invalidated   = [];
            $this->perm          = AA::$perm;
            $this->pagecache     = (new \ReflectionProperty(AA::class, 'pagecache'))->getValue();

            $cache = new class extends PageCache {
                public function invalidateFor($strings, $type = 'M', ?int $stored_before = null): int
                {
                    ModuleDeleteInvalidatesTest::$invalidated[] = [$strings, count(RecordingDb::$log)];
                    return 0;
                }
            };
            (new \ReflectionProperty(AA::class, 'pagecache'))->setValue(null, $cache);

            AA::$perm = new class ([]) extends AA_Perm {
                public function delPermObject($objectID, string $objectType): bool
                {
                    return true;
                }
            };
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            AA::$perm            = $this->perm;
            (new \ReflectionProperty(AA::class, 'pagecache'))->setValue(null, $this->pagecache);
            RecordingDb::reset();
        }

        public function test_deleteModules_invalidates_the_module_after_its_row_is_deleted(): void
        {
            $this->assertTrue(AA_Module::deleteModules([self::MODULE]));

            $row_deleted = null;
            foreach (RecordingDb::$log as $i => $sql) {
                if (preg_match('/^DELETE\b.*\bFROM `?module`? /', $sql)) {
                    $row_deleted = $i;
                }
            }
            $this->assertNotNull($row_deleted, 'the module row is deleted');
            $this->assertCount(1, self::$invalidated);
            $this->assertSame(self::MODULE, self::$invalidated[0][0]);
            $this->assertGreaterThan($row_deleted, self::$invalidated[0][1], 'invalidated only after the module row is gone');
        }

        public function test_deleteModules_refused_id_invalidates_nothing(): void
        {
            $this->assertFalse(AA_Module::deleteModules(['not-an-id']));
            $this->assertSame([], self::$invalidated);
        }
    }
}
