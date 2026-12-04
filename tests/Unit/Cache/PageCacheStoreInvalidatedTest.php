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
     * store() therefore asks the database how long ago a tag of the page was invalidated - before it
     * writes and again after its commit - and a page whose render is older than that is not kept.
     */
    final class PageCacheStoreInvalidatedTest extends TestCase
    {
        private const SLICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        /** seconds the render of the tests takes before it stores */
        private const RENDER  = 10.0;
        private const ASK_AGE = 'SELECT UNIX_TIMESTAMP() + MICROSECOND(NOW(6)) / 1000000 - MAX(CAST(`content` AS DECIMAL(20,6))) AS age FROM `pagecache`';

        private mixed $request_time;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs']           = [new RecordingDb()];
            $this->request_time            = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
            $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - self::RENDER;
            mt_srand(7);   // store() plans the purge of old rows by chance - not in these tests
        }

        protected function tearDown(): void
        {
            if ($this->request_time === null) {
                unset($_SERVER['REQUEST_TIME_FLOAT']);
            } else {
                $_SERVER['REQUEST_TIME_FLOAT'] = $this->request_time;
            }
            $GLOBALS['spareDBs']     = [];
            RecordingDb::reset();
            mt_srand();
        }

        /** seconds since the newest mark of the page's tags, as the database tells them; null = no tag was
         *  ever invalidated
         *  @param ?float $before what the lookup before the write finds, when it differs */
        private static function invalidatedAgo(?float $age, ?float $before = null): void
        {
            $asked = 0;
            RecordingDb::$answer = static function (string $sql) use ($age, $before, &$asked): array {
                if (!str_starts_with($sql, self::ASK_AGE)) {
                    return [];
                }
                $told = ($asked++ === 0 && $before !== null) ? $before : $age;
                return [['age' => ($told === null) ? null : number_format($told, 6, '.', '')]];
            };
        }

        private static function store(string $key = 'page1', array $tags = [self::SLICE]): bool
        {
            // $force: tests/bootstrap.php switches the page cache off
            return (new PageCache(600))->store($key, 'content', new CacheStr2find($tags), true);
        }

        public function test_store_looks_the_invalidations_of_its_tags_up_after_the_commit(): void
        {
            self::invalidatedAgo(null);

            $this->assertTrue(self::store('page1', [self::SLICE, self::OTHER]));

            $commit = array_search('COMMIT', RecordingDb::$log, true);
            $lookup = array_key_last(RecordingDb::$log);
            $this->assertNotFalse($commit);
            $this->assertGreaterThan($commit, $lookup, 'inside the transaction the lookup would miss a mark written meanwhile');
            $this->assertStringStartsWith(
                self::ASK_AGE . " WHERE id IN ('" . PageCache::markId('M=' . self::SLICE) . "','" . PageCache::markId('M=' . self::OTHER) . "')",
                RecordingDb::$log[$lookup],
                'by the primary key, and the age by the clock of the database alone',
            );
            $this->assertSame(0, RecordingDb::count('DELETE FROM `pagecache` '), 'the page stays');
        }

        /** @return array<string, array{float, bool}>  seconds since the last invalidation, whether the page stays */
        public static function invalidations(): array
        {
            return [
                'an hour ago'                  => [3600.0, true],
                'a minute before the render'   => [self::RENDER + 60, true],
                'in the middle of the render'  => [self::RENDER / 2, false],
                'just now'                     => [0.001, false],
            ];
        }

        #[DataProvider('invalidations')]
        public function test_store_keeps_the_page_only_when_no_tag_was_invalidated_since_the_render_began(float $ago, bool $stays): void
        {
            self::invalidatedAgo($ago);

            $this->assertSame($stays, self::store());
            if (!$stays) {
                $this->assertCount(1, RecordingDb::$log, 'known before the write: the page is not written at all');
            }
            $this->assertSame(0, RecordingDb::count("DELETE FROM `pagecache` WHERE id IN ('page1')"));
        }

        /** @return array<string, array{?float, float, bool}>  age of the mark, age of the render, refused */
        public static function ages(): array
        {
            $margin = PageCache::MARK_MARGIN;
            return [
                'never invalidated'                        => [null, 5.0, false],
                'invalidated during the render'            => [2.0, 5.0, true],
                'the moment the render began'              => [5.0, 5.0, true],
                'before the render, within the margin'     => [5.0 + $margin, 5.0, true],
                'before the render, past the margin'       => [5.0 + $margin + 0.01, 5.0, false],
                'a render begun right after the mark'      => [$margin + 0.1, 0.05, false],
                'the clock of the request went back'       => [$margin + 0.01, -3.0, false],
                '... which does not shorten the margin'    => [$margin, -3.0, true],
                // a mark with the tag as its content, written before the times were precise, reads as 1970
                'a mark of the older form'                 => [1_800_000_000.0, 5.0, false],
            ];
        }

        #[DataProvider('ages')]
        public function test_refusedByMark(?float $mark_age, float $render_age, bool $refused): void
        {
            $this->assertSame($refused, PageCache::refusedByMark($mark_age, $render_age));
        }

        /** the invalidation came between the lookup before the write and the commit */
        public function test_store_takes_the_page_back_when_a_tag_was_invalidated_while_it_was_written(): void
        {
            self::invalidatedAgo(0.001, 3600.0);

            $this->assertFalse(self::store());
            $this->assertSame(1, RecordingDb::count("DELETE FROM `pagecache` WHERE id IN ('page1')"));
            $this->assertSame(2, RecordingDb::count('DELETE FROM `pagecache_str2find`'), 'its tags go with it');
        }

        /** a page that changes an item of its slice while it renders ({updateitem}) is not stored */
        public function test_store_after_an_invalidation_of_the_same_request_writes_nothing(): void
        {
            $mark = PageCache::markId('M=' . self::SLICE);
            RecordingDb::$answer = static fn(string $sql): array => match (true) {
                str_starts_with($sql, 'SELECT ' . PageCache::DB_NOW . ' AS now')       => [['now' => '1800000000.250000']],
                str_starts_with($sql, self::ASK_AGE) && str_contains($sql, $mark) => [['age' => '0.004000']],
                str_starts_with($sql, self::ASK_AGE)                              => [['age' => null]],
                default                                                           => [],
            };
            $cache = new PageCache(600);
            $cache->invalidateFor(self::SLICE);
            $this->assertSame(1, RecordingDb::count('REPLACE INTO `pagecache`'));
            $sent = count(RecordingDb::$log);

            $this->assertFalse($cache->store('page1', 'content', new CacheStr2find([self::SLICE]), true));
            $this->assertCount($sent + 1, RecordingDb::$log, 'the lookup only');
            $this->assertTrue($cache->store('page2', 'content', new CacheStr2find([self::OTHER]), true), 'a page of another slice is stored');
        }

        /** a request without its start time (none known in PHP) is taken for one running for ever */
        public function test_store_without_the_start_of_the_request_refuses_after_any_mark(): void
        {
            unset($_SERVER['REQUEST_TIME_FLOAT']);
            $request_time = $_SERVER['REQUEST_TIME'] ?? null;
            unset($_SERVER['REQUEST_TIME']);
            self::invalidatedAgo(3600.0);
            try {
                $this->assertFalse(self::store());
            } finally {
                if ($request_time !== null) {
                    $_SERVER['REQUEST_TIME'] = $request_time;
                }
            }
        }

        public function test_store_without_tags_asks_nothing(): void
        {
            $this->assertTrue(self::store('page1', []));
            $this->assertSame(0, RecordingDb::count(self::ASK_AGE));
        }

        public function test_storeVaried_refused_page_is_not_reported_as_cached(): void
        {
            self::invalidatedAgo(0.001);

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
