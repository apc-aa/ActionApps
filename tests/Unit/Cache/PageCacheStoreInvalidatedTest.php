<?php

declare(strict_types=1);

// PageCache::store() runs on DB_AA and Metabase, whose getDB()/freeDB() live in include/locsess.php
// (loaded by the RecordingDb fixture) and need the constants include/config.php normally provides.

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

namespace Tests\Unit\Cache {

    use AA\Cache\CacheStr2find;
    use AA\Cache\PageCache;
    use AA\IO\DB\DB_AA;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * A render reads its slices and stores the page later. When a slice is invalidated in between, the
     * invalidation finds no page to delete and the page made of the old data would stay until CACHE_TTL.
     * store() therefore looks, after its commit, whether a tag of the page was invalidated since the
     * request began, and takes the page back.
     */
    final class PageCacheStoreInvalidatedTest extends TestCase
    {
        private const SLICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        private const BEGAN = 1_800_000_000;

        private mixed $request_time;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs']      = [new RecordingDb()];
            $this->request_time       = $_SERVER['REQUEST_TIME'] ?? null;
            $_SERVER['REQUEST_TIME']  = self::BEGAN;
            mt_srand(7);   // store() plans the purge of old rows by chance - not in these tests
        }

        protected function tearDown(): void
        {
            if ($this->request_time === null) {
                unset($_SERVER['REQUEST_TIME']);
            } else {
                $_SERVER['REQUEST_TIME'] = $this->request_time;
            }
            $GLOBALS['spareDBs']     = [];
            RecordingDb::reset();
            mt_srand();
        }

        /** the newest mark of the page's tags, as the lookups find it; null = no tag was ever invalidated
         *  @param ?int $before what the lookup before the write finds, when it differs */
        private static function lastInvalidation(?int $time, ?int $before = null): void
        {
            $asked = 0;
            RecordingDb::$answer = static function (string $sql) use ($time, $before, &$asked): array {
                if (!str_starts_with($sql, 'SELECT MAX(`stored`) AS last FROM `pagecache`')) {
                    return [];
                }
                return [['last' => ($asked++ === 0 && $before !== null) ? $before : $time]];
            };
        }

        private static function store(string $key = 'page1', array $tags = [self::SLICE]): bool
        {
            // $force: tests/bootstrap.php switches the page cache off
            return (new PageCache(600))->store($key, 'content', new CacheStr2find($tags), true);
        }

        public function test_store_looks_the_invalidations_of_its_tags_up_after_the_commit(): void
        {
            self::lastInvalidation(null);

            $this->assertTrue(self::store('page1', [self::SLICE, self::OTHER]));

            $commit = array_search('COMMIT', RecordingDb::$log, true);
            $lookup = array_key_last(RecordingDb::$log);
            $this->assertNotFalse($commit);
            $this->assertGreaterThan($commit, $lookup, 'inside the transaction the lookup would miss a mark written meanwhile');
            $this->assertStringStartsWith(
                "SELECT MAX(`stored`) AS last FROM `pagecache` WHERE id IN ('" . PageCache::markId('M=' . self::SLICE) . "','" . PageCache::markId('M=' . self::OTHER) . "')",
                RecordingDb::$log[$lookup],
                'by the primary key',
            );
            $this->assertSame(0, RecordingDb::count('DELETE FROM `pagecache` '), 'the page stays');
        }

        /** @return array<string, array{int, bool}>  time of the last invalidation, whether the page stays */
        public static function invalidations(): array
        {
            return [
                'long before the request'     => [self::BEGAN - 3600, true],
                'just outside the margin'     => [self::BEGAN - PageCache::CLOCK_MARGIN - 1, true],
                'at the margin'               => [self::BEGAN - PageCache::CLOCK_MARGIN, false],
                'the second the render began' => [self::BEGAN, false],
                'during the render'           => [self::BEGAN + 1, false],
            ];
        }

        #[DataProvider('invalidations')]
        public function test_store_keeps_the_page_only_when_no_tag_was_invalidated_since_the_render_began(int $invalidated, bool $stays): void
        {
            self::lastInvalidation($invalidated);

            $this->assertSame($stays, self::store());
            if (!$stays) {
                $this->assertCount(1, RecordingDb::$log, 'known before the write: the page is not written at all');
            }
            $this->assertSame(0, RecordingDb::count("DELETE FROM `pagecache` WHERE id IN ('page1')"));
        }

        /** the invalidation came between the lookup before the write and the commit */
        public function test_store_takes_the_page_back_when_a_tag_was_invalidated_while_it_was_written(): void
        {
            self::lastInvalidation(self::BEGAN + 1, self::BEGAN - 3600);

            $this->assertFalse(self::store());
            $this->assertSame(1, RecordingDb::count("DELETE FROM `pagecache` WHERE id IN ('page1')"));
            $this->assertSame(2, RecordingDb::count('DELETE FROM `pagecache_str2find`'), 'its tags go with it');
        }

        /** a page that changes an item of its slice while it renders ({updateitem}) is not stored */
        public function test_store_after_an_invalidation_of_the_same_request_writes_nothing(): void
        {
            $_SERVER['REQUEST_TIME'] = time();
            $cache = new PageCache(600);
            $cache->invalidateFor(self::SLICE);
            $mark = PageCache::markId('M=' . self::SLICE);
            RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, $mark) ? [['last' => time()]] : [];
            $sent = count(RecordingDb::$log);

            $this->assertFalse($cache->store('page1', 'content', new CacheStr2find([self::SLICE]), true));
            $this->assertCount($sent + 1, RecordingDb::$log, 'the lookup only');
            $this->assertTrue($cache->store('page2', 'content', new CacheStr2find([self::OTHER]), true), 'a page of another slice is stored');
        }

        public function test_store_without_tags_asks_nothing(): void
        {
            $this->assertTrue(self::store('page1', []));
            $this->assertSame(0, RecordingDb::count('SELECT MAX(`stored`)'));
        }

        public function test_storeVaried_refused_page_is_not_reported_as_cached(): void
        {
            self::lastInvalidation(self::BEGAN + 1);

            $this->assertFalse((new PageCache(600))->storeVaried('key', 'content', new CacheStr2find([self::SLICE]), true));
        }

        /** the content may be made of rows nobody else sees yet, and the lookup would read the transaction's view */
        public function test_store_inside_a_transaction_stores_nothing(): void
        {
            $stored = DB_AA::transaction(static fn(): bool => self::store());

            $this->assertFalse($stored);
            $this->assertSame(['BEGIN', 'COMMIT'], RecordingDb::$log);
        }
    }
}
