<?php

declare(strict_types=1);

/**
 * QueryZidsTop() reads only the first rows of a listing: the SQL QueryZids() sends for a LIMIT, one row more.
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

    use AA\Util\LogOnce;
    use AA\View\ListCount;
    use AA\View\ListTop;
    use AA_Field;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\ListingSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;
    use Tests\Unit\Legacy\Fixtures\SqliteListing;

    final class QueryZidsTopTest extends TestCase
    {
        private const SLICE  = '9b2023b8a4e8d6c1ef76f58c81578399';
        private const SLICE2 = '4c0e4ba4e5d9d7a0d1c2b3a4f5e6d7c8';

        private ListingSlice $slice;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/fixtures/listing_fixtures.php';
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            LogOnce::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            $GLOBALS['slice_info'] = $GLOBALS['vid'] = $GLOBALS['view_info'] = null;   // read by the SQL comment
            $this->slice = new ListingSlice(self::SLICE, self::fields(self::SLICE));
            new ListingSlice(self::SLICE2, self::fields(self::SLICE2));
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            unset($GLOBALS['slice_info'], $GLOBALS['vid'], $GLOBALS['view_info'], $GLOBALS['QueryIDsCount']);
            ListingSlice::forget(self::SLICE);
            ListingSlice::forget(self::SLICE2);
            RecordingDb::reset();
            LogOnce::reset();
        }

        /** @return AA_Field[] */
        private static function fields(string $slice_id): array
        {
            $field = static fn(string $id, int $text_stored, string $in_item_tbl = '', string $show = ''): AA_Field
                => new AA_Field(['id' => $id, 'slice_id' => pack_id($slice_id), 'text_stored' => $text_stored, 'in_item_tbl' => $in_item_tbl, 'input_show_func' => $show] + array_fill_keys(AA_Field::USED_FIELDS, ''));
            return [
                $field('headline........', 1),
                $field('category.......1', 1),
                $field('category.......7', 1),
                $field('switch.........2', 0),
                $field('category........', 1, '', 'sel:news_categories'),
                $field('relation.......1', 1, '', 'sel:#sLiCe-' . self::SLICE),
                $field('publish_date....', 0, 'publish_date'),
                $field('posted_by.......', 1, 'posted_by'),
                $field('highlight.......', 0, 'highlight'),
            ];
        }

        private const FILLED   = ['category.......1' => 1, 'operator' => 'NOTNULL', 'value' => '1'];
        private const EMPTY    = ['category.......7' => 1, 'operator' => 'ISNULL', 'value' => '1'];
        private const RELATED  = ['headline........@relation.......1' => 1, 'operator' => '=', 'value' => 'x'];
        private const NEWEST   = [['publish_date....' => 'd', 'limit' => 0]];

        /** the SQL statements of item ids sent so far */
        private static function selects(): array
        {
            return array_values(array_filter(RecordingDb::$log, static fn($s) => str_contains($s, ' as itemid')));
        }

        /** the one id SELECT QueryZids() sends */
        private static function queryZidsSql(array $slices, array $conds, array $sort, int $limit): string
        {
            RecordingDb::$log = [];
            QueryZids($slices, $conds, $sort, 'ACTIVE', 0, null, 'LIKE', $limit);
            $selects = self::selects();
            self::assertCount(1, $selects);
            return $selects[0];
        }

        /** the bin condition carries the current time; whitespace of the joins as written in the code */
        private static function pinned(string $sql): string
        {
            return preg_replace(["/(publish_date <= |expiry_date > )'\\d+'/", '/\s+/'], ["\$1'%NOW%'", ' '], $sql);
        }

        public static function listings(): array
        {
            $slice = '0x' . self::SLICE;
            $bins  = "item.status_code=1 AND item.publish_date <= '%NOW%' AND item.expiry_date > '%NOW%'";
            return [
                'inner'      => [[self::SLICE], [self::FILLED], self::NEWEST,
                    "SELECT DISTINCT item.id as itemid FROM item INNER JOIN content as c0 ON (c0.item_id=item.id AND (c0.field_id='category.......1' )) WHERE item.slice_id = $slice AND $bins AND (((\"c0\".\"text\" IS NOT NULL) AND (\"c0\".\"text\"<>''))) ORDER BY item.publish_date DESC -- AA slice: " . self::SLICE],
                'left'       => [[self::SLICE], [self::EMPTY], self::NEWEST,
                    "SELECT DISTINCT item.id as itemid FROM item LEFT JOIN content as c0 ON (c0.item_id=item.id AND (c0.field_id='category.......7' OR c0.field_id is NULL)) WHERE item.slice_id = $slice AND $bins AND (((\"c0\".\"text\" IS NULL) OR (\"c0\".\"text\"=''))) ORDER BY item.publish_date DESC -- AA slice: " . self::SLICE],
                'relation'   => [[self::SLICE], [self::RELATED], self::NEWEST,
                    "SELECT DISTINCT item.id as itemid FROM item LEFT JOIN content as c0 ON (c0.item_id=item.id AND (c0.field_id='relation.......1' OR c0.field_id is NULL)) LEFT JOIN content as c1 ON (c1.item_id=UNHEX(c0.text) AND (c1.field_id='headline........' OR c1.field_id is NULL) AND EXISTS (SELECT 1 FROM item AS r1 WHERE r1.id=c1.item_id AND r1.slice_id=$slice)) WHERE item.slice_id = $slice AND $bins AND ((\"c1\".\"text\"= 'x')) ORDER BY item.publish_date DESC -- AA slice: " . self::SLICE],
                'two slices' => [[self::SLICE, self::SLICE2], [self::FILLED, self::EMPTY], [],
                    "SELECT DISTINCT item.id as itemid FROM item INNER JOIN content as c0 ON (c0.item_id=item.id AND (c0.field_id='category.......1' )) LEFT JOIN content as c1 ON (c1.item_id=item.id AND (c1.field_id='category.......7' OR c1.field_id is NULL)) WHERE item.slice_id IN ($slice,0x" . self::SLICE2 . ") AND $bins AND (((\"c0\".\"text\" IS NOT NULL) AND (\"c0\".\"text\"<>''))) AND (((\"c1\".\"text\" IS NULL) OR (\"c1\".\"text\"=''))) ORDER BY item.publish_date DESC -- AA slice: " . self::SLICE . '-' . self::SLICE2],
            ];
        }

        /** QueryZids() without LIMIT sends the SQL it sent before; the top path defers exactly that SQL for the count
         *  (a relation condition keeps its join - no top path there) */
        #[DataProvider('listings')]
        public function test_fullSql_isUnchanged(array $slices, array $conds, array $sort, string $expected): void
        {
            $whole = self::queryZidsSql($slices, $conds, $sort, 0);
            self::assertSame($expected, self::pinned($whole));

            self::answerRows(10);
            RecordingDb::$log = [];
            $top = QueryZidsTop($slices, $conds, $sort, 'ACTIVE', 3);
            self::assertSame(10, $top->count->get());
            $joined = isset($conds[0]) && $conds[0] === self::RELATED;   // no top - the whole list at once
            self::assertCount($joined ? 1 : 2, self::selects());
            self::assertSame(self::timeless($whole), self::timeless(self::selects()[$joined ? 0 : 1]));
        }

        public static function topListings(): array
        {
            return [
                'inner'      => [[self::SLICE], [self::FILLED], self::NEWEST],
                'left'       => [[self::SLICE], [self::EMPTY], self::NEWEST],
                'two slices' => [[self::SLICE, self::SLICE2], [self::FILLED, self::EMPTY], []],
                'no conds'   => [[self::SLICE], [], []],
                'two keys'   => [[self::SLICE], [self::FILLED], [['posted_by.......' => 'a', 'limit' => 0], ['publish_date....' => 'd', 'limit' => 0]]],
                'random'     => [[self::SLICE], [self::EMPTY], [['random' => 1]]],
            ];
        }

        #[DataProvider('topListings')]
        public function test_topSql_isTheLimitSqlWithOneMoreRow(array $slices, array $conds, array $sort): void
        {
            $limited = self::queryZidsSql($slices, $conds, $sort, 6);

            self::answerRows(10);
            RecordingDb::$log = [];
            QueryZidsTop($slices, $conds, $sort, 'ACTIVE', 5);
            self::assertCount(1, self::selects());
            self::assertSame(self::timeless($limited), self::timeless(self::selects()[0]));
        }

        public static function topDoesNotPay(): array
        {
            return [
                'condition through a relation' => [[self::SLICE], [self::RELATED], self::NEWEST, 3, 'a join in the query'],
                'order by a content field'     => [[self::SLICE], [self::FILLED], [['headline........' => 'a', 'limit' => 0]], 3, 'a join in the query'],
                'order by priority'            => [[self::SLICE], [], [['category........' => '9', 'limit' => 0]], 3, 'a join in the query'],
                'group limit'                  => [[self::SLICE], [], [['publish_date....' => 'd', 'limit' => 2]], 3, 'a group limit in the query'],
                'no rows asked'                => [[self::SLICE], [self::FILLED], self::NEWEST, 0, '0 rows'],
                'no slice for the fields'      => [[], [self::FILLED], self::NEWEST, 3, 'no slice'],
                'no slice'                     => [[], [], [], 3, 'no slice'],
            ];
        }

        /** the whole list as QueryZids() reads it - the same statements, ids and count; the conditions resolved once */
        #[DataProvider('topDoesNotPay')]
        public function test_wholeList_whenTopDoesNotPay(array $slices, array $conds, array $sort, int $n, string $why): void
        {
            $db = self::sqlite(10);
            // the priority order joins `constant`, which SQLite has not - no item then
            RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, 'constant') ? [] : $db->answer($sql);
            $GLOBALS['QueryIDsCount'] = 42;
            // the group limit counts the items of a group in an array it never fills first
            set_error_handler(static fn(int $no): bool => $no === E_WARNING);
            try {
                $whole   = QueryZids($slices, $conds, $sort, 'ACTIVE');
                $asked   = array_map(self::timeless(...), self::selects());
                $counted = $GLOBALS['QueryIDsCount'];
                RecordingDb::$log = [];
                $GLOBALS['QueryIDsCount'] = 42;

                $said = 'before';
                $top  = QueryZidsTop($slices, $conds, $sort, 'ACTIVE', $n, $said);
            } finally {
                restore_error_handler();
            }

            self::assertSame($why, $said);
            self::assertSame($asked, array_map(self::timeless(...), self::selects()));
            self::assertSame($whole->longids(), $top->zids->longids());
            self::assertTrue($top->count->isKnown());
            self::assertSame($whole->count(), $top->count->get());
            self::assertSame($counted, $GLOBALS['QueryIDsCount'], 'set as QueryZids() sets it, or left');
        }

        public function test_why_emptyWhenTheTopIsRead(): void
        {
            self::answerRows(10);
            $said = 'before';

            QueryZidsTop([self::SLICE], [self::EMPTY], self::NEWEST, 'ACTIVE', 3, $said);

            self::assertSame('', $said);
        }

        /** no bound on the length: even a top longer than the list is read by the top path */
        #[DataProvider('anyLength')]
        public function test_top_anyLength(array $conds, int $expected): void
        {
            self::sqlite(40);
            $whole = QueryZids([self::SLICE], $conds, self::NEWEST)->longids();
            self::assertCount($expected, $whole);

            $top = QueryZidsTop([self::SLICE], $conds, self::NEWEST, 'ACTIVE', 1000000);

            self::assertSame($whole, $top->zids->longids());
            self::assertTrue($top->count->isKnown());
            self::assertSame($expected, $top->count->get());
            self::assertSame($expected, $GLOBALS['QueryIDsCount']);
        }

        public static function anyLength(): array
        {
            return [
                'a value'  => [[self::VALUE_X], 22],
                'no value' => [[self::EMPTY], 16],
            ];
        }

        /** a text column of `item`, a random order and an order by an unknown field (no ORDER BY at all) - any n
         *  items of the list will do */
        #[DataProvider('anyOrder')]
        public function test_top_whateverTheOrder(array $sort, bool $ordered): void
        {
            self::sqlite(40);
            $whole = QueryZids([self::SLICE], [self::FILLED], $sort)->longids();
            RecordingDb::$log = [];

            foreach ([1, 3, 30, 100] as $n) {
                $top = QueryZidsTop([self::SLICE], [self::FILLED], $sort, 'ACTIVE', $n);
                $ids = $top->zids->longids();

                self::assertCount(min($n, count($whole)), $ids, "n=$n");
                self::assertSame([], array_diff($ids, $whole), "n=$n");
                self::assertSame(count($whole), $top->count->get(), "n=$n");
                self::assertSame('p', $top->zids->onetype());
            }
            self::assertSame($ordered, str_contains(self::selects()[0], 'ORDER BY'));
        }

        public static function anyOrder(): array
        {
            return [
                'text column of item' => [[['posted_by.......' => 'd', 'limit' => 0]], true],
                'random'              => [[['random' => 1]], true],
                'unknown field'       => [[['unknown_field...' => 'a', 'limit' => 0]], false],
            ];
        }

        /** the time in the bin condition cannot be moved in a test; a slice setting that answers otherwise on each
         *  read stands in for it - both SQLs must select from the same items */
        public function test_binCondition_sameInBothSqls(): void
        {
            $reads = ['nocheck_pending' => 0, 'nocheck_expired' => 0];
            foreach (array_keys($reads) as $setting) {
                $this->slice->settings[$setting] = static function () use (&$reads, $setting): string {
                    return (++$reads[$setting] % 2) ? '1' : '';
                };
            }
            self::answerRows(10);

            $top = QueryZidsTop([self::SLICE], [], [], 'ACTIVE', 3);
            $top->count->get();

            [$top_sql, $whole_sql] = self::selects();
            self::assertStringNotContainsString('publish_date <=', $top_sql, 'nocheck_pending was 1 at the first read');
            $where = static fn(string $sql): string => explode(' ORDER BY ', explode(' WHERE ', $sql)[1])[0];
            self::assertSame($where($top_sql), $where($whole_sql));
            self::assertSame(['nocheck_pending' => 1, 'nocheck_expired' => 1], $reads);
        }

        public function test_fewerRows_isWholeListWithKnownCount(): void
        {
            self::sqlite(10);
            $whole = QueryZids([self::SLICE], [self::FILLED], self::NEWEST)->longids();   // 6 items
            RecordingDb::$log = [];

            $top = QueryZidsTop([self::SLICE], [self::FILLED], self::NEWEST, 'ACTIVE', 6);

            self::assertInstanceOf(ListTop::class, $top);
            self::assertSame($whole, $top->zids->longids());
            self::assertTrue($top->count->isKnown());
            self::assertSame(6, $top->count->get());
            self::assertSame(6, $GLOBALS['QueryIDsCount']);
            self::assertCount(1, self::selects(), 'the whole list is not asked for again');
        }

        public function test_moreRows_cutsAndCountsLater(): void
        {
            self::sqlite(10);
            $whole = QueryZids([self::SLICE], [self::FILLED], self::NEWEST)->longids();   // 6 items
            RecordingDb::$log = [];

            $top = QueryZidsTop([self::SLICE], [self::FILLED], self::NEWEST, 'ACTIVE', 3);

            self::assertSame(array_slice($whole, 0, 3), $top->zids->longids());
            self::assertSame('p', $top->zids->onetype());
            self::assertFalse($top->count->isKnown());
            self::assertSame($top->count, $GLOBALS['QueryIDsCount'], 'the unknown count');
            self::assertCount(1, self::selects(), 'nothing counted without a reader');

            $GLOBALS['QueryIDsCount'] = 2;   // a later listing of the same request
            self::assertSame(6, $top->count->get());
            self::assertSame(6, $top->count->get());
            self::assertSame('6', (string) $top->count);
            self::assertTrue($top->count->isKnown());
            self::assertCount(2, self::selects(), 'the whole list is run once');
            self::assertSame(2, $GLOBALS['QueryIDsCount'], 'counting leaves the count of the later listing');
        }

        public function test_moreRows_countGlobalStaysTheObjectWhenCounted(): void
        {
            self::sqlite(10);
            $top = QueryZidsTop([self::SLICE], [], self::NEWEST, 'ACTIVE', 3);

            self::assertSame(8, $top->count->get());
            self::assertInstanceOf(ListCount::class, $GLOBALS['QueryIDsCount']);
            self::assertSame($top->count, $GLOBALS['QueryIDsCount']);
        }

        /** without ties the top is the start of the whole list */
        #[DataProvider('ordersWithoutTies')]
        public function test_topIds_equalStartOfWholeList(array $conds, array $sort, int $n): void
        {
            self::sqlite(40);
            $whole = QueryZids([self::SLICE], $conds, $sort)->longids();
            self::assertGreaterThan(3, count($whole));

            $top = QueryZidsTop([self::SLICE], $conds, $sort, 'ACTIVE', $n);

            self::assertSame(array_slice($whole, 0, $n), $top->zids->longids());
            self::assertSame(count($whole), $top->count->get());
        }

        public static function ordersWithoutTies(): array
        {
            $sorts = [
                'newest'             => self::NEWEST,
                'oldest'             => [['publish_date....' => 'a', 'limit' => 0]],
                'author, newest'     => [['posted_by.......' => 'a', 'limit' => 0], ['publish_date....' => 'd', 'limit' => 0]],
                'author desc, oldest' => [['posted_by.......' => 'd', 'limit' => 0], ['publish_date....' => 'a', 'limit' => 0]],
            ];
            $conds = [
                'no condition' => [],
                'inner'        => [self::FILLED],    // several values of the field: the join repeats the item
                'left'         => [self::EMPTY],
                'a value'      => [self::VALUE_X],
            ];
            $cases = [];
            foreach ($sorts as $sort_name => $sort) {
                foreach ($conds as $cond_name => $cond) {
                    foreach ([1, 3, 30] as $n) {
                        $cases["$sort_name, $cond_name, $n"] = [$cond, $sort, $n];
                    }
                }
            }
            return $cases;
        }

        /** items equal in the order may come in another order or be others of the same value - only the values and
         *  the membership hold */
        #[DataProvider('ordersWithTies')]
        public function test_ties_sameOrderValuesAndItemsOfTheList(array $conds, array $sort, string $column, int $n): void
        {
            $db = self::sqlite(40);
            $whole = QueryZids([self::SLICE], $conds, $sort)->longids();

            $ids = QueryZidsTop([self::SLICE], $conds, $sort, 'ACTIVE', $n)->zids->longids();

            $values = static fn(array $ids): array => array_map(static fn(string $id) => $db->column($id, $column), $ids);
            self::assertSame($values(array_slice($whole, 0, $n)), $values($ids));
            self::assertSame([], array_diff($ids, $whole));
        }

        public static function ordersWithTies(): array
        {
            return [
                'author'         => [[], [['posted_by.......' => 'a', 'limit' => 0]], 'posted_by', 5],
                'author desc'    => [[self::FILLED], [['posted_by.......' => 'd', 'limit' => 0]], 'posted_by', 7],
                'highlight'      => [[self::EMPTY], [['highlight.......' => 'd', 'limit' => 0]], 'highlight', 4],
            ];
        }

        /** a refused protected field is noted once - the conditions and the order are resolved once for both SQLs */
        public function test_conditionsResolvedOnce(): void
        {
            $this->slice->protected = ['category.......7' => true];
            $refused = [['category.......7' => 'a', 'limit' => 0], ['publish_date....' => 'd', 'limit' => 0]];   // a sort on it is dropped
            self::sqlite(10);
            QueryZids([self::SLICE], [], $refused);
            $reads = $this->slice->protected_reads;
            self::assertGreaterThan(0, $reads);
            LogOnce::reset();
            $this->slice->protected_reads = 0;
            RecordingDb::$log = [];

            $top = QueryZidsTop([self::SLICE], [], $refused, 'ACTIVE', 3);
            self::assertSame($reads, $this->slice->protected_reads);
            self::assertSame(1, self::logged());

            LogOnce::reset();   // counting must not resolve them again
            self::assertSame(8, $top->count->get());
            self::assertSame($reads, $this->slice->protected_reads);
            self::assertSame(1, self::logged());
        }

        private const VALUE_X = ['category.......1' => 1, 'operator' => '==', 'value' => 'x'];

        /** the log rows written so far */
        private static function logged(): int
        {
            return count(array_filter(RecordingDb::$log, static fn($s) => str_starts_with($s, 'INSERT INTO `log`')));
        }

        /** every id SELECT finds $count items */
        private static function answerRows(int $count): void
        {
            RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, ' as itemid')
                ? array_map(static fn(int $i): array => ['itemid' => pack_id(sprintf('%032x', 0x1000 + $i))], range(1, $count))
                : [];
        }

        /**
         * $count items in SQLite, item i: published i hours before a day ago; posted by one of 4 authors; highlight
         * 0/1; category.......1 none (i%3 = 2), 'x' (i%3 = 1) or 'x', 'y' (i%3 = 0); category.......7 'z' for even
         * i. Every fifth item is expired, so the bins count.
         */
        private static function sqlite(int $count): SqliteListing
        {
            $db = new SqliteListing();
            $day_ago = time() - 86400;
            for ($i = 1; $i <= $count; ++$i) {
                $content = array_filter([
                    'category.......1' => [[], ['x'], ['x', 'y']][$i % 3 === 0 ? 2 : ($i % 3 === 1 ? 1 : 0)],
                    'category.......7' => ($i % 2) ? [] : ['z'],
                    'headline........' => ["item $i"],
                ]);
                $columns = ['publish_date' => $day_ago - $i * 3600, 'posted_by' => 'author' . ($i % 4), 'highlight' => $i % 2];
                if ($i % 5 === 0) {
                    $columns['expiry_date'] = time() - 3600;
                }
                $db->item(sprintf('%032x', 0x1000 + $i), self::SLICE, $columns, $content);
            }
            RecordingDb::$answer = $db->answer(...);
            return $db;
        }

        /** the bin condition carries the current time - two SQLs built a moment apart may straddle a step */
        private static function timeless(string $sql): string
        {
            return preg_replace("/(publish_date <= |expiry_date > )'\\d+'/", "\$1'%NOW%'", $sql);
        }
    }
}
