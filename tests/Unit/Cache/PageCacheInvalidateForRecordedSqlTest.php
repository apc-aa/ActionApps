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
        /** the statement that writes the mark of a tag */
        private const MARK   = 'INSERT INTO `pagecache` (`id`, `content`, `stored`, `flag`) VALUES ';
        private const LOOKUP = 'SELECT pagecache_id FROM pagecache_str2find';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            self::database();
        }

        /** @param list<list<string>> $found the pages each lookup of an invalidation finds, the last one for all the later
         *  @param ?callable         $then  runs with every lookup - the time the delete after it takes */
        private static function database(array $found = [[]], ?callable $then = null): void
        {
            $lookup = 0;
            RecordingDb::$answer = static function (string $sql) use ($found, $then, &$lookup): array {
                if (!str_starts_with($sql, self::LOOKUP)) {
                    return [];
                }
                $then && $then();
                $keys = $found[min($lookup++, count($found) - 1)];
                return array_map(static fn(string $key): array => ['pagecache_id' => $key], $keys);
            };
        }

        /** a cache whose clock the test moves */
        private static function cache(): PageCache
        {
            return new class (10800) extends PageCache {
                public float $now = 1000.0;

                protected function clock(): float
                {
                    return $this->now;
                }
            };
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

        public function test_invalidateFor_unbounded_lookup_is_the_historical_statement(): void
        {
            self::database([['k1'], []]);

            $deleted = self::cache()->invalidateFor(self::SLICE);

            $this->assertSame(1, $deleted);
            $this->assertSame(self::LOOKUP . " WHERE str2find = 'M=" . self::SLICE . "'", RecordingDb::$log[1]);
        }

        /** a render that read the old data stores its page after the lookup - store() must find the mark by then */
        public function test_invalidateFor_marks_the_tag_before_it_looks_the_pages_up(): void
        {
            $before = time();
            self::cache()->invalidateFor(self::SLICE);

            $now = preg_quote(PageCache::DB_NOW, '/');
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote(self::MARK, '/') . "\\('" . PageCache::markId('M=' . self::SLICE) . "', $now, (\\d+), " . PageCache::FLAG_INVALIDATED . '\\)'
                . " ON DUPLICATE KEY UPDATE `content` = GREATEST\\($now, CAST\\(`content` AS DECIMAL\\(20,6\\)\\)\\), `stored` = \\1, `flag` = " . PageCache::FLAG_INVALIDATED . '$/',
                RecordingDb::$log[0],
                'the time is the database server\'s, read by the statement that writes it, and never older than the mark already there',
            );
            preg_match('/, (\d+), \d+\)/', RecordingDb::$log[0], $m);
            $this->assertGreaterThanOrEqual($before, (int) $m[1], 'the purge of old rows takes the mark by this');
            $this->assertStringStartsWith(self::LOOKUP, RecordingDb::$log[1]);
        }

        public function test_invalidateFor_each_tag_gets_its_mark(): void
        {
            self::cache()->invalidateFor([self::SLICE, self::OTHER]);

            $this->assertSame(2, RecordingDb::count(self::MARK));
            $this->assertStringContainsString("'" . PageCache::markId('M=' . self::OTHER) . "'", RecordingDb::$log[1]);
            $this->assertNotSame(PageCache::markId('M=' . self::SLICE), PageCache::markId('M=' . self::OTHER));
            $this->assertSame(32, strlen(PageCache::markId('M=' . self::SLICE)), 'fits pagecache.id');
        }

        /** an import stores hundreds of items of one slice a second - they would write the same row again and again */
        public function test_invalidateFor_the_same_tag_is_marked_once_in_a_while(): void
        {
            $cache = self::cache();
            for ($i = 0; $i < 5; $i++) {
                $cache->invalidateFor(self::SLICE);
                $cache->now += 0.01;
            }
            $this->assertSame(5, RecordingDb::count(self::LOOKUP), 'the pages are looked up every time');
            $this->assertSame(1, RecordingDb::count(self::MARK));

            $cache->now += 0.1;
            $cache->invalidateFor(self::SLICE);
            $this->assertSame(2, RecordingDb::count(self::MARK), 'an older mark would no longer refuse the renders begun before this invalidation');
        }

        // --- pages stored while the delete ran ---

        /** A render that began during the delete may have read a part not deleted yet. When it began long
         *  after the mark, store() lets its page in - so the invalidation marks and looks again. */
        public function test_invalidateFor_after_a_long_delete_marks_and_looks_again(): void
        {
            $cache = self::cache();
            self::database([['k1'], ['k2'], []], static function () use ($cache): void {
                $cache->now += 0.5;
            });

            $this->assertSame(2, $cache->invalidateFor(self::SLICE));
            $kinds = array_map(static fn(string $sql): string => substr($sql, 0, 6), RecordingDb::$log);
            $this->assertSame(
                ['INSERT', 'SELECT', 'DELETE', 'DELETE', 'INSERT', 'SELECT', 'DELETE', 'DELETE', 'INSERT', 'SELECT'],
                $kinds,
                'the mark first in every pass; the last pass found nothing',
            );
            $this->assertStringContainsString("'k2'", RecordingDb::$log[6]);
        }

        public function test_invalidateFor_after_a_quick_delete_is_done(): void
        {
            $cache = self::cache();
            self::database([['k1']], static function () use ($cache): void {
                $cache->now += 0.15;
            });

            $this->assertSame(1, $cache->invalidateFor(self::SLICE));
            $this->assertSame(1, RecordingDb::count(self::LOOKUP), 'the mark still refuses whatever began during the delete');
        }

        /** the mark this process wrote a while ago stands for this invalidation too - its age counts */
        public function test_invalidateFor_a_quick_delete_after_an_older_mark_looks_again(): void
        {
            $cache = self::cache();
            $cache->invalidateFor(self::SLICE);
            $cache->now += 0.09;
            self::database([['k1'], []], static function () use ($cache): void {
                $cache->now += 0.15;
            });
            $sent = count(RecordingDb::$log);

            $cache->invalidateFor(self::SLICE);

            $this->assertStringStartsWith(self::LOOKUP, RecordingDb::$log[$sent], 'no new mark for the first pass');
            $this->assertSame(3, RecordingDb::count(self::LOOKUP), 'one of the first call, two of the second');
        }

        /** with several tags the oldest of their marks decides - a page holds any of them */
        public function test_invalidateFor_the_oldest_mark_of_the_tags_counts(): void
        {
            $cache = self::cache();
            $cache->invalidateFor(self::SLICE);
            $cache->now += 0.08;
            self::database([['k1'], []], static function () use ($cache): void {
                $cache->now += 0.15;
            });
            $sent = count(RecordingDb::$log);

            $cache->invalidateFor([self::SLICE, self::OTHER]);

            $this->assertStringContainsString("'" . PageCache::markId('M=' . self::OTHER) . "'", RecordingDb::$log[$sent], 'only the other tag is marked anew');
            $this->assertSame(3, RecordingDb::count(self::LOOKUP), '0.15 s after the new mark, but 0.23 s after the older one');
        }

        public function test_invalidateFor_nothing_deleted_means_no_part_could_be_read_meanwhile(): void
        {
            $cache = self::cache();
            self::database([[]], static function () use ($cache): void {
                $cache->now += 5;
            });

            $this->assertSame(0, $cache->invalidateFor(self::SLICE));
            $this->assertSame(1, RecordingDb::count(self::LOOKUP));
        }

        public function test_invalidateFor_does_not_chase_new_pages_for_ever_and_reports_it(): void
        {
            $cache = self::cache();
            self::database([['k1'], ['k2'], ['k3'], ['k4']], static function () use ($cache): void {
                $cache->now += 0.5;
            });
            LogOnce::reset();

            $this->assertSame(3, $cache->invalidateFor(self::SLICE));
            $this->assertSame(3, RecordingDb::count(self::LOOKUP));
            $this->assertStringContainsString("'" . PageCache::MARK_FAILED_EVENT . "','passes','M=" . self::SLICE . "'", implode("\n", RecordingDb::$log), 'State Check shows it');
        }

        /** a page stored again under its key and deleted again is one page */
        public function test_invalidateFor_counts_a_page_once(): void
        {
            $cache = self::cache();
            self::database([['k1'], ['k1'], []], static function () use ($cache): void {
                $cache->now += 0.5;
            });

            $this->assertSame(1, $cache->invalidateFor(self::SLICE));
        }

        /** the purge of expired rows picks its newest old page - a mark has no tags to anchor the purge of the tags */
        public function test_invalidateOlder_does_not_anchor_on_a_mark(): void
        {
            PageCache::invalidateOlder(5000);

            $this->assertMatchesRegularExpression('/^SELECT `id` FROM `pagecache` WHERE `stored` < 5000 AND \(flag IS NULL\s+OR flag <> ' . PageCache::FLAG_INVALIDATED . '\) ORDER BY `stored` DESC/', RecordingDb::$log[0]);
        }

        /** the date sweep asks only after the renders in flight had time to store - and a mark with every
         *  run would keep pages of the slice out of the cache again and again */
        public function test_invalidateFor_bounded_writes_no_mark(): void
        {
            (new PageCache(10800))->invalidateFor([self::SLICE], 'M', 2000);

            $this->assertSame(0, RecordingDb::count(self::MARK));
        }

        public function test_invalidateFor_a_failed_mark_does_not_stop_the_invalidation(): void
        {
            $tried = 0;
            RecordingDb::$fail_if = static function (string $sql) use (&$tried): ?string {
                if (!str_starts_with($sql, self::MARK)) {
                    return null;
                }
                $tried++;
                return 'Lock wait timeout exceeded';
            };
            self::database([['k1'], []]);
            LogOnce::reset();

            $this->assertSame(1, self::cache()->invalidateFor(self::SLICE));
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
            $this->assertSame(1, RecordingDb::count(self::MARK));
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
            $this->assertSame(2, RecordingDb::count(self::MARK));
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
