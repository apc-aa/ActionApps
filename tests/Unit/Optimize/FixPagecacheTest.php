<?php

declare(strict_types=1);

// FixPagecache runs on DB_AA, whose getDB()/freeDB() live in include/locsess.php (loaded by the
// RecordingDb fixture) and need the constants include/config.php normally provides. Safe test values.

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

namespace Tests\Unit\Optimize {

    use AA\Cache\PageCache;
    use AA\Optimize\FixPagecache;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /** The repair of FixPagecache tells what it removed - and that it removed nothing when the database refused. */
    final class FixPagecacheTest extends TestCase
    {
        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            // one tag without its page, one page without tags
            RecordingDb::$answer = static fn(string $sql): array => match (true) {
                str_starts_with($sql, 'SELECT pagecache_str2find.*') => [['id' => 5, 'pagecache_id' => 'gone', 'str2find' => 'M=x']],
                str_starts_with($sql, 'SELECT pagecache.*')          => [
                    ['id' => 'untagged', 'content' => 'page', 'stored' => 1, 'flag' => 0],
                    ['id' => 'old', 'content' => 'page of an older AA', 'stored' => 1, 'flag' => null],
                    ['id' => 'mark', 'content' => 'M=x', 'stored' => 1, 'flag' => PageCache::FLAG_INVALIDATED],
                ],
                default                                              => [],
            };
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            RecordingDb::reset();
        }

        /** the mark of a slice's last invalidation is a pagecache row without tags by design */
        public function test_invalidation_marks_are_not_pages_without_tags(): void
        {
            RecordingDb::$affected = static fn(string $sql): int => 1;
            $optimize = new FixPagecache();

            // repair4ids() takes only the ids the check itself reports
            $this->assertSame('del 0 + 1', $optimize->repair4ids(['p:untagged', 'p:old', 'p:mark']));
            $deletes = array_values(array_filter(RecordingDb::$log, static fn(string $sql): bool => str_starts_with($sql, 'DELETE')));
            $this->assertCount(1, $deletes);
            $this->assertStringContainsString("'untagged','old'", $deletes[0]);
            $this->assertStringNotContainsString('mark', $deletes[0]);
        }

        public function test_repair4ids_removes_both_kinds_and_counts_them(): void
        {
            RecordingDb::$affected = static fn(string $sql): int => str_contains($sql, 'pagecache_str2find') ? 1 : 2;
            $optimize = new FixPagecache();

            $this->assertSame('del 1 + 2', $optimize->repair4ids(['s:5', 'p:untagged']));
            $this->assertSame(2, RecordingDb::count('DELETE'));
        }

        public function test_repair4ids_refused_delete_is_a_failed_repair(): void
        {
            RecordingDb::$refuse_on = 'DELETE FROM `pagecache_str2find`';
            $optimize = new FixPagecache();

            $this->assertFalse($optimize->repair4ids(['s:5', 'p:untagged']));
            $this->assertStringContainsString('pagecache_str2find were not removed', $optimize->report());
            $this->assertSame(1, RecordingDb::count('DELETE FROM `pagecache` '), 'the other table is still repaired');
        }

        public function test_repair_reports_the_refusal(): void
        {
            RecordingDb::$refuse_on = 'DELETE FROM `pagecache` ';

            $this->assertFalse((new FixPagecache())->repair());
        }
    }
}
