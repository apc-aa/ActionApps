<?php

declare(strict_types=1);

// PageCache::invalidateFor() runs on DB_AA::select() + Cvarset, whose getDB()/freeDB()
// live in include/locsess.php (loaded by the RecordingDb fixture) and need the constants
// include/config.php normally provides. Safe test values, defined first.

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

    use AA\Cache\PageCache;
    use AA\IO\DB\DB_AA;
    use AA\Util\LogOnce;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * The real PageCache::invalidateFor() executed against a recording DB handle:
     * pins the SQL the optional $stored_before bound emits (JOIN on pagecache,
     * strict `<`), that the key list is deduplicated and counted, and that the
     * unbounded call still issues the historical statement - after the mark of the
     * invalidation - and that inside a transaction all of it waits for the commit.
     */
    final class PageCacheInvalidateForRecordedSqlTest extends TestCase
    {
        private const SLICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            RecordingDb::reset();
        }

        public function test_bounded_lookup_joins_pagecache_and_deletes_only_the_selected_keys(): void
        {
            RecordingDb::$answer = static fn(string $sql) => str_contains($sql, 'JOIN pagecache p')
                ? [['pagecache_id' => 'old1'], ['pagecache_id' => 'old1'], ['pagecache_id' => 'old2']]   // a page tagged twice
                : [];

            $deleted = (new PageCache(10800))->invalidateFor([self::SLICE], 'M', 2000);

            $this->assertSame(2, $deleted, 'deduplicated key count');
            $this->assertSame(
                "SELECT s.pagecache_id FROM pagecache_str2find s JOIN pagecache p ON p.id = s.pagecache_id WHERE s.str2find = 'M=" . self::SLICE . "' AND p.stored < 2000",
                RecordingDb::$log[0],
            );
            $this->assertCount(3, RecordingDb::$log, 'one lookup + one DELETE per table');
            $this->assertMatchesRegularExpression("/^DELETE .*pagecache_str2find.*pagecache_id IN \\('old1','old2'\\)/", RecordingDb::$log[1]);
            $this->assertMatchesRegularExpression("/^DELETE .*`?pagecache`? .*\\bid IN \\('old1','old2'\\)/", RecordingDb::$log[2]);
        }

        /** a page stored between the two DELETEs is removed by the second one, never left untagged */
        public function test_invalidateById_deletes_the_tags_before_the_pages(): void
        {
            (new PageCache(10800))->invalidateById(['k1', 'k2']);

            $this->assertCount(2, RecordingDb::$log);
            $this->assertStringContainsString('pagecache_str2find', RecordingDb::$log[0]);
            $this->assertStringNotContainsString('pagecache_str2find', RecordingDb::$log[1]);
            $this->assertMatchesRegularExpression("/^DELETE .*`?pagecache`? .*\\bid IN \\('k1','k2'\\)/", RecordingDb::$log[1]);
        }

        public function test_invalidateById_deletes_the_pages_even_when_the_tags_delete_fails(): void
        {
            RecordingDb::$fail_if = static fn(string $sql) => str_contains($sql, 'pagecache_str2find') ? 'Deadlock found' : null;

            (new PageCache(10800))->invalidateById(['k1']);

            $this->assertSame(1, RecordingDb::count('DELETE'), 'the failed tags DELETE is not logged, the pages DELETE is');
            $this->assertStringNotContainsString('pagecache_str2find', RecordingDb::$log[0]);
        }

        /** the tags are gone by then - pages left behind would be untagged */
        public function test_invalidateById_retries_a_failed_pages_delete_once(): void
        {
            $fails = 1;
            RecordingDb::$fail_if = static function (string $sql) use (&$fails): ?string {
                if (!str_contains($sql, 'pagecache_str2find') && ($fails > 0)) {
                    $fails--;
                    return 'Deadlock found';
                }
                return null;
            };

            (new PageCache(10800))->invalidateById(['k1']);

            $this->assertCount(2, RecordingDb::$log, 'tags DELETE + the retried pages DELETE');
            $this->assertStringNotContainsString('pagecache_str2find', RecordingDb::$log[1]);
        }

        public function test_invalidateById_with_no_keys_sends_nothing(): void
        {
            (new PageCache(10800))->invalidateById([]);

            $this->assertSame([], RecordingDb::$log);
        }

        public function test_unbounded_lookup_is_the_historical_statement(): void
        {
            RecordingDb::$answer = static fn(string $sql) => [['pagecache_id' => 'k1']];

            $deleted = (new PageCache(10800))->invalidateFor(self::SLICE);

            $this->assertSame(1, $deleted);
            $this->assertSame("SELECT pagecache_id FROM pagecache_str2find WHERE str2find = 'M=" . self::SLICE . "'", RecordingDb::$log[1]);
        }

        /** a render that read the old data stores its page after the lookup - store() must find the mark by then */
        public function test_unbounded_invalidation_marks_the_tag_before_it_looks_the_pages_up(): void
        {
            $before = time();
            (new PageCache(10800))->invalidateFor(self::SLICE);

            $tag = 'M=' . self::SLICE;
            $this->assertMatchesRegularExpression(
                "/^REPLACE INTO `pagecache` \\(`id`,`content`,`stored`,`flag`\\) VALUES \\('" . PageCache::markId($tag) . "','" . $tag . "',(\\d+)," . PageCache::FLAG_INVALIDATED . "\\)$/",
                RecordingDb::$log[0],
            );
            preg_match('/,(\d+),\d+\)$/', RecordingDb::$log[0], $m);
            $this->assertGreaterThanOrEqual($before, (int) $m[1]);
            $this->assertStringStartsWith('SELECT pagecache_id FROM pagecache_str2find', RecordingDb::$log[1]);
        }

        public function test_each_tag_gets_its_mark(): void
        {
            (new PageCache(10800))->invalidateFor([self::SLICE, self::OTHER]);

            $this->assertSame(2, RecordingDb::count('REPLACE INTO `pagecache`'));
            $this->assertStringContainsString("'" . PageCache::markId('M=' . self::OTHER) . "'", RecordingDb::$log[1]);
            $this->assertNotSame(PageCache::markId('M=' . self::SLICE), PageCache::markId('M=' . self::OTHER));
            $this->assertSame(32, strlen(PageCache::markId('M=' . self::SLICE)), 'fits pagecache.id');
        }

        /** an import stores hundreds of items of one slice a second - the mark is one row with a time in seconds */
        public function test_the_same_tag_is_marked_once_a_second(): void
        {
            $cache = new PageCache(10800);
            for ($i = 0; $i < 5; $i++) {
                $cache->invalidateFor(self::SLICE);
            }

            $this->assertSame(5, RecordingDb::count('SELECT pagecache_id FROM pagecache_str2find'), 'the pages are looked up every time');
            $this->assertLessThanOrEqual(2, RecordingDb::count('REPLACE INTO `pagecache`'), 'two when the second changed meanwhile');
        }

        /** the purge of expired rows picks its newest old page - a mark has no tags to anchor the purge of the tags */
        public function test_the_purge_does_not_anchor_on_a_mark(): void
        {
            PageCache::invalidateOlder(5000);

            $this->assertMatchesRegularExpression('/^SELECT `id` FROM `pagecache` WHERE `stored` < 5000 AND \(flag IS NULL\s+OR flag <> ' . PageCache::FLAG_INVALIDATED . '\) ORDER BY `stored` DESC/', RecordingDb::$log[0]);
        }

        /** the date sweep asks only after the renders in flight had time to store - and a mark with every
         *  run would keep pages of the slice out of the cache again and again */
        public function test_bounded_invalidation_writes_no_mark(): void
        {
            (new PageCache(10800))->invalidateFor([self::SLICE], 'M', 2000);

            $this->assertSame(0, RecordingDb::count('REPLACE'));
        }

        public function test_a_failed_mark_does_not_stop_the_invalidation(): void
        {
            $tried = 0;
            RecordingDb::$fail_if = static function (string $sql) use (&$tried): ?string {
                if (!str_starts_with($sql, 'REPLACE')) {
                    return null;
                }
                $tried++;
                return 'Lock wait timeout exceeded';
            };
            RecordingDb::$answer  = static fn(string $sql) => str_contains($sql, 'pagecache_str2find') ? [['pagecache_id' => 'k1']] : [];
            LogOnce::reset();

            $this->assertSame(1, (new PageCache(10800))->invalidateFor(self::SLICE));
            $this->assertSame(2, RecordingDb::count('DELETE'));
            $this->assertSame(2, $tried, 'tried once more');
            $this->assertSame(1, RecordingDb::count("INSERT INTO `log` (`time`,`user`,`type`,`selector`,`params`) VALUES"), 'State Check shows it');
            $this->assertStringContainsString("'" . PageCache::MARK_FAILED_EVENT . "','mark','M=" . self::SLICE . "'", implode("\n", RecordingDb::$log));
        }

        // --- inside DB_AA::transaction() ---

        /** nobody else sees the change before the commit: a page rendered until then would be stored from
         *  the old data after the invalidation */
        public function test_inside_a_transaction_the_invalidation_waits_for_the_commit(): void
        {
            $cache  = new PageCache(10800);
            $inside = null;
            $ret    = DB_AA::transaction(static function () use ($cache, &$inside): int {
                $ret    = $cache->invalidateFor(self::SLICE);
                $inside = RecordingDb::$log;
                return $ret;
            });

            $this->assertSame(0, $ret, 'nothing selected yet');
            $this->assertSame(['BEGIN'], $inside, 'no statement of the cache inside the transaction');
            $this->assertSame(1, RecordingDb::count('REPLACE INTO `pagecache`'));
            $this->assertSame(1, RecordingDb::count('SELECT pagecache_id FROM pagecache_str2find'));
        }

        public function test_a_transaction_storing_many_items_of_a_slice_invalidates_it_once(): void
        {
            $cache = new PageCache(10800);
            DB_AA::transaction(static function () use ($cache): void {
                $cache->invalidateFor(self::SLICE);
                $cache->invalidateFor([self::SLICE, self::OTHER]);
                $cache->invalidateFor(self::SLICE);
            });

            $this->assertSame(2, RecordingDb::count('SELECT pagecache_id FROM pagecache_str2find'), 'one lookup per tag');
            $this->assertSame(2, RecordingDb::count('REPLACE INTO `pagecache`'));
        }

        public function test_a_rolled_back_transaction_invalidates_nothing(): void
        {
            $cache = new PageCache(10800);
            try {
                DB_AA::transaction(static function () use ($cache): void {
                    $cache->invalidateFor(self::SLICE);
                    throw new \RuntimeException('the item was not stored');
                });
            } catch (\RuntimeException) {
                // expected
            }

            $this->assertSame(['BEGIN', 'ROLLBACK'], RecordingDb::$log);
        }

        /** cached.php serves a row by an id from the request - the mark of a tag is not a cached file */
        public function test_a_mark_is_never_read_as_content(): void
        {
            RecordingDb::$answer = static fn(string $sql) => [['stored' => time(), 'content' => 'M=' . self::SLICE, 'flag' => PageCache::FLAG_INVALIDATED]];

            $this->assertFalse((new PageCache(10800))->getById(PageCache::markId('M=' . self::SLICE)));
        }

        /** what the transaction changes is invalidated only after its commit - a cached row may be the one it replaces */
        public function test_the_cache_is_not_read_inside_a_transaction(): void
        {
            RecordingDb::$answer = static fn(string $sql) => str_contains($sql, '`content`') ? [['stored' => time(), 'content' => 'cached', 'flag' => 0]] : [];
            $cache = new PageCache(10800);
            $this->assertSame('cached', $cache->getById('k1'), 'sanity: read outside a transaction');

            $seen = [];
            DB_AA::transaction(static function () use ($cache, &$seen): void {
                $seen[] = $cache->getById('k1');
                $cache->invalidateFor(self::SLICE);
                $seen[] = $cache->getById('k1');
            });
            $seen[] = $cache->getById('k1');

            $this->assertSame([false, false, 'cached'], $seen);
        }

        public function test_nothing_selected_issues_no_delete(): void
        {
            RecordingDb::$answer = static fn(string $sql) => [];

            $this->assertSame(0, (new PageCache(10800))->invalidateFor([self::SLICE], 'M', 2000));
            $this->assertCount(1, RecordingDb::$log, 'the idempotent second run costs one SELECT and nothing else');
        }
    }
}
