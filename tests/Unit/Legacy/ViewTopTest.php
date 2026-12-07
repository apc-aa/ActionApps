<?php

declare(strict_types=1);

/**
 * A view listing the first few items reads only them (QueryZidsTop(): the SQL with LIMIT n+1), when nothing it
 * shows needs the whole list - and shows what it showed with the whole list.
 */

namespace {
    foreach ([
        'AA_INSTAL_URL'        => 'http://localhost/aa/',
        'AA_INSTAL_PATH'       => '/aa/',
        'IMG_UPLOAD_PATH'      => sys_get_temp_dir() . '/',
        'AA_BASE_PATH'         => dirname(__DIR__, 3) . '/',
        'PERM_LIB'             => 'sql',
        'DB_HOST'              => 'localhost',
        'DB_NAME'              => 'aa_test',
        'DB_USER'              => 'aa',
        'DB_PASSWORD'          => '',
        'DEFAULT_LANG_INCLUDE' => 'en-utf8_news_lang.php',
        'SCROLLER_LENGTH'      => 3,
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA;
    use AA\Util\LogOnce;
    use AA_Debug;
    use AA_Field;
    use AA_Module;
    use AA_Showview;
    use AA_Stringexpand_View;
    use AA_View;
    use AA_Views;
    use Closure;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use ReflectionProperty;
    use Tests\Unit\Legacy\Fixtures\ListingSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;
    use Tests\Unit\Legacy\Fixtures\SqliteListing;
    use zids;

    final class ViewTopTest extends TestCase
    {
        private const SLICE  = '9b2023b8a4e8d6c1ef76f58c81578399';
        private const SLICE2 = '4c0e4ba4e5d9d7a0d1c2b3a4f5e6d7c8';
        private const LIST   = 61;
        private const INNER  = 62;
        private const BANNER = 63;

        private SqliteListing $db;

        /** @var array{mixed, mixed, mixed, mixed, int, AA_Debug} what a view changes */
        private array $saved;

        public static function setUpBeforeClass(): void
        {
            // loading locsess.php warns about the missing web request
            set_error_handler(static fn(): bool => true);
            try {
                require_once __DIR__ . '/../fixtures/util_shims.php';
                require_once __DIR__ . '/fixtures/store_fixtures.php';
                require_once __DIR__ . '/fixtures/listing_fixtures.php';
                require_once __DIR__ . '/../../../include/view.php';
            } finally {
                restore_error_handler();
            }
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            LogOnce::reset();
            $this->db = new SqliteListing();
            RecordingDb::$answer = fn(string $sql): array => $this->db->answerWithContent($sql);
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            $this->saved = [AA::$langnum, AA::$slice_id, $GLOBALS['apc_state'] ?? null, $GLOBALS['QueryIDsCount'] ?? null, AA::$debug, AA::$dbg];
            $GLOBALS['apc_state']['router'] = 'test';   // the language of the page is set - no language file read
            AA::$langnum = [1];
            new ListingSlice(self::SLICE, self::fields(self::SLICE));
            new ListingSlice(self::SLICE2, self::fields(self::SLICE2));
            self::views([]);
        }

        protected function tearDown(): void
        {
            $views = AA_Views::singleton();
            (new ReflectionProperty($views, 'a'))->setValue($views, []);
            ListingSlice::forget(self::SLICE);
            ListingSlice::forget(self::SLICE2);
            [AA::$langnum, AA::$slice_id, $GLOBALS['apc_state'], $GLOBALS['QueryIDsCount'], AA::$debug, AA::$dbg] = $this->saved;
            unset($GLOBALS['slice_info'], $GLOBALS['vid'], $GLOBALS['view_info'], $GLOBALS['mlxView']);
            $GLOBALS['spareDBs'] = [];
            RecordingDb::reset();
            LogOnce::reset();
            AA::Contentcache()->clear();
        }

        /** @return AA_Field[] */
        private static function fields(string $slice_id): array
        {
            $field = static fn(string $id, int $text_stored, string $in_item_tbl = '', array $more = []): AA_Field
                => new AA_Field($more + ['id' => $id, 'slice_id' => pack_id($slice_id), 'text_stored' => $text_stored, 'in_item_tbl' => $in_item_tbl] + array_fill_keys(AA_Field::USED_FIELDS, ''));
            return [
                // the count through an alias of the slice - not in the texts of the view
                $field('headline........', 1, '', ['alias1' => '_#HEADLINE', 'alias1_func' => 'f_h', 'alias2' => '_#FOUND___', 'alias2_func' => 'f_t:found _#ID_COUNT']),
                $field('category.......1', 1),
                $field('id..............', 1, 'id'),
                $field('publish_date....', 0, 'publish_date'),
                $field('posted_by.......', 1, 'posted_by'),
            ];
        }

        /**
         * The listing LIST (newest first, 3 items) with these settings of the view, and INNER - a listing of SLICE2
         * printing its count.
         * @param array<string, string> $list
         */
        private static function views(array $list): void
        {
            $view = static fn(int $vid, string $slice_id, array $fields): AA_View => new AA_View($vid, $fields + [
                'id'            => (string) $vid,
                'slice_id'      => pack_id($slice_id),
                'type'          => 'list',
                'deleted'       => '0',
                'flag'          => '0',
                'lang_file'     => 'en-utf8_news_lang.php',
                'before'        => '<ul>',
                'odd'           => '<li>_#HEADLINE</li>',
                'even'          => '',
                'after'         => '</ul>',
                'row_delimiter' => '',
                'noitem_msg'    => 'none',
                'listlen'       => '3',
                'scroller'      => '0',
                'group_by1'     => '',
                'group_by2'     => '',
                'order1'        => 'publish_date....',
                'o1_direction'  => '1',
                'order2'        => '',
            ]);
            $views = AA_Views::singleton();
            (new ReflectionProperty($views, 'a'))->setValue($views, [
                self::LIST   => $view(self::LIST, self::SLICE, $list),
                self::INNER  => $view(self::INNER, self::SLICE2, ['before' => '(', 'odd' => '', 'after' => '_#ID_COUNT)', 'listlen' => '1']),
                self::BANNER => $view(self::BANNER, self::SLICE, ['type' => 'static', 'odd' => '<li>ad</li>']),
            ]);
        }

        /** $count items of the slice, each a day older than the one before, headlines named by their order */
        private function items(int $count): void
        {
            for ($i = 1; $i <= $count; ++$i) {
                $this->db->item(self::item($i), self::SLICE, ['publish_date' => time() - $i * 86400], ['headline........' => ["h$i"]]);
            }
        }

        /** the output of the view; $top false renders it as before - always from the whole list */
        private static function show(array $param, bool $top = true): string
        {
            $param += ['vid' => self::LIST];
            $showview = $top ? new AA_Showview($param) : new class ($param) extends AA_Showview {
                protected function topLength(AA_View $view, $zids, ?array $sort, bool $mlx, string &$why = ''): int
                {
                    return 0;
                }
            };
            set_error_handler(static fn(int $no): bool => in_array($no, [E_WARNING, E_NOTICE, E_DEPRECATED], true));
            try {
                return $showview->getViewOutput();
            } finally {
                restore_error_handler();
                AA::Contentcache()->clear();
            }
        }

        /** the id SELECTs asked, the top ones are those with LIMIT */
        private static function idSelects(): array
        {
            return array_values(array_filter(RecordingDb::$log, static fn(string $sql): bool => str_contains($sql, ' as itemid')));
        }

        private static function readTop(): bool
        {
            return (bool) array_filter(self::idSelects(), static fn(string $sql): bool => str_contains($sql, ' LIMIT '));
        }

        /** @return array<string, array{array<string, string>, array<string, mixed>, bool}> settings of the view, parameters of the call, read the top */
        public static function rules(): array
        {
            $count = static fn(string $text, string $in): array => ["count in $in" => [[$in => $text], [], false]];
            return [
                'every rule holds'           => [[], [], true],
                'digest'                     => [['type' => 'digest'], [], true],
                'rss'                        => [['type' => 'rss'], [], true],
                'urls'                       => [['type' => 'urls'], [], true],
                'script'                     => [['type' => 'script'], [], true],
                'calendar'                   => [['type' => 'calendar'], [], false],
                'ids of the call'            => [[], ['zids' => [self::item(1), self::item(2)]], false],
                'page'                       => [[], ['page' => '1'], false],
                'page of pages'              => [[], ['page' => '1-2'], false],
                'scroller with xpage'        => [['scroller' => '1'], [], false],
                'continuing scroller'        => [['scroller' => '2'], [], false],
                'random'                     => [[], ['random' => '1'], false],
                'random order'               => [[], ['sort' => 'random'], true],
                'order by an unknown field'  => [['order1' => 'unknown.........'], [], true],
                'n-th group'                 => [[], ['listlen' => '-2'], false],
                'no listlen'                 => [['listlen' => '0'], [], false],
                'from and to'                => [[], ['from' => '2', 'to' => '3'], true],
                'group by of the view'       => [['group_by1' => 'posted_by.......'], [], false],
                'group by of the call'       => [[], ['group_by' => 'posted_by.......'], false],
                'no group by of the call'    => [['group_by1' => 'posted_by.......'], ['group_by' => ''], true],
                'sort alias'                 => [['group_by2' => '_#HEADLINE'], [], false],
                'group limit'                => [[], ['group_limit' => '2'], false],
                'MLX slice'                  => [[], ['mlx' => true], false],
                ...$count('_#ID_COUNT', 'before'),
                ...$count('<li>_#ID_COUNT</li>', 'odd'),
                ...$count('<li>_#ID_COUNT</li>', 'even'),
                ...$count('{scroller}', 'after'),
                ...$count('{pager:x}', 'row_delimiter'),
                ...$count('none of _#ID_COUNT', 'noitem_msg'),
                'count in noitem of the call' => [[], ['noitem' => 'none of _#ID_COUNT'], false],
            ];
        }

        /** the id of the $i-th item of the slice */
        private static function item(int $i, string $slice_id = self::SLICE): string
        {
            return sprintf('%s%031x', ($slice_id === self::SLICE) ? 'a' : 'b', $i);
        }

        #[DataProvider('rules')]
        public function test_topPath_onlyWhenEveryRuleHolds(array $view, array $param, bool $top): void
        {
            $this->items(7);
            self::views($view);
            if (isset($param['zids'])) {
                $param['zids'] = new zids($param['zids'], 'l');
            }
            if ($param['mlx'] ?? false) {
                AA_Module::getModule(self::SLICE)->settings['mlxctrl'] = pack_id(self::SLICE2);
                unset($param['mlx']);
            }
            try {
                self::show($param);
            } catch (\Throwable) {
                // the continuing scroller asks the site router, which the test has not - the query is done by then
            }
            self::assertNotSame([], self::idSelects());
            self::assertSame($top, self::readTop());
        }

        /** @return array<string, array{Closure(): string}> calls with ids, none of them there */
        public static function noIds(): array
        {
            return [
                // a slice the request may not list - ViewSlices::narrow()
                'refused slice' => [static fn(): string => self::show(['from_request' => true, 'slices' => ['dead0000000000000000000000000000']])],
                // cmd[]=x-<vid>- with no id
                'x without ids' => [static fn(): string => self::show(['zids' => new zids()])],
                'only ids'      => [static fn(): string => AA_Stringexpand_View::output(self::LIST, '', null, true)],
            ];
        }

        /** an empty zids is no item, not no ids: nothing found, no query of the slice */
        #[DataProvider('noIds')]
        public function test_emptyIds_listNothing(Closure $show): void
        {
            $this->items(7);
            set_error_handler(static fn(int $no): bool => in_array($no, [E_WARNING, E_NOTICE, E_DEPRECATED], true));
            try {
                $output = $show();
            } finally {
                restore_error_handler();
            }
            self::assertSame('none', $output);
            self::assertFalse(self::readTop());
        }

        /** @return array<string, array{int, array<string, string>, array<string, mixed>, string}> items, settings of the view, parameters of the call, output */
        public static function outputs(): array
        {
            $rows = static fn(int ...$i): string => '<ul>' . implode('', array_map(static fn(int $i): string => "<li>h$i</li>", $i)) . '</ul>';
            return [
                'more items than shown'   => [7, [], [], $rows(1, 2, 3), 1],
                'fewer items than listlen' => [2, [], [], $rows(1, 2), 1],
                'just listlen items'      => [3, [], [], $rows(1, 2, 3), 1],
                'no item'                 => [0, [], [], 'none', 1],
                'from and to'             => [7, [], ['from' => '2', 'to' => '4'], $rows(2, 3, 4), 1],
                'from past the items'     => [3, [], ['from' => '4'], 'none', 1],
                'listlen of the call'     => [7, [], ['listlen' => '5'], $rows(1, 2, 3, 4, 5), 1],
                'rows and delimiter'      => [7, ['even_odd_differ' => '1', 'even' => '<li class=e>_#HEADLINE</li>', 'row_delimiter' => '|'], [], '<ul><li>h1</li>|<li class=e>h2</li>|<li>h3</li></ul>', 1],
                'banners'                 => [7, [], ['banner' => ['1-' . self::BANNER . '-norandom', '3-' . self::BANNER . '-norandom']], '<ul><li>h1</li><li>ad</li><li>h2</li><li>h3</li></ul>', 1],
                'count in an alias'       => [7, ['odd' => '<li>_#HEADLINE _#FOUND___</li>'], [], '<ul><li>h1 found 7</li><li>h2 found 7</li><li>h3 found 7</li></ul>', 2],
                'count in an alias, few'  => [2, ['odd' => '<li>_#HEADLINE _#FOUND___</li>'], [], '<ul><li>h1 found 2</li><li>h2 found 2</li></ul>', 1],
                'more slices'             => [7, [], ['slices' => [self::SLICE, self::SLICE2]], '<ul><li>h1</li><li>s1</li><li>h2</li></ul>', 1],
                'rss'                     => [7, ['type' => 'rss'], [], $rows(1, 2, 3), 1],
                // the item table alone - short ids are the numbers of the items
                'urls'                    => [7, ['type' => 'urls', 'odd' => '<li>{short_id........}</li>'], [], '<ul><li>1</li><li>2</li><li>3</li></ul>', 1],
            ];
        }

        /** the top path shows what the whole list showed - no ties among the items shown */
        #[DataProvider('outputs')]
        public function test_output_sameWithAndWithoutTopPath(int $items, array $view, array $param, string $output, int $selects): void
        {
            $this->items($items);
            $this->db->item(self::item(1, self::SLICE2), self::SLICE2, ['publish_date' => time() - 86400 - 3600], ['headline........' => ['s1']]);
            self::views($view);

            self::assertSame($output, self::show($param));
            self::assertTrue(self::readTop(), 'the top path');
            self::assertCount($selects, self::idSelects(), 'the whole list only for a count printed');
            RecordingDb::$log = [];
            self::assertSame($output, self::show($param, false));
            self::assertFalse(self::readTop());
        }

        /** from + listlen + the one row more would not be an int - the whole list, as before */
        public function test_hugeListlen_listsTheWholeList(): void
        {
            $this->items(4);

            self::assertSame('<ul><li>h2</li><li>h3</li><li>h4</li></ul>', self::show(['listlen' => (string) PHP_INT_MAX, 'from' => '2']));
            self::assertFalse(self::readTop());
        }

        /** a debug log written to the test */
        private static function recordDebug(int $bits): object
        {
            AA::$debug = $bits;
            return AA::$dbg = new class extends AA_Debug {
                /** @var list<array{string, list<mixed>}> */
                public array $said = [];

                public function _do($func, $params): void
                {
                    $this->said[] = [$func, $params];
                }

                public function _groupstart($group): void {}

                public function _groupend($group): void {}

                public function _logtime($group): void {}

                /** the messages of $func starting $text, with what came with them */
                public function said(string $func, string $text): array
                {
                    return array_values(array_filter($this->said, static fn(array $s): bool => ($s[0] === $func) && str_starts_with((string) ($s[1][0] ?? ''), $text)));
                }
            };
        }

        /** @return array<string, array{array<string, string>, array<string, mixed>, string}> */
        public static function debugLines(): array
        {
            return [
                'top'          => [[], [], 'view ' . self::LIST . ': the listing reads its first 3 items'],
                'from and to'  => [[], ['from' => '2', 'to' => '4'], 'view ' . self::LIST . ': the listing reads its first 4 items'],
                'groups'       => [['group_by1' => 'posted_by.......'], [], 'view ' . self::LIST . ': the listing reads the whole list - groups'],
                'the count'    => [['after' => '_#ID_COUNT'], [], 'view ' . self::LIST . ': the listing reads the whole list - the count in the texts of the view'],
                'a join'       => [['order1' => 'headline........'], [], 'view ' . self::LIST . ': the listing reads the whole list - a join in the query'],
                'n-th group'   => [[], ['listlen' => '-2'], 'view ' . self::LIST . ': the listing reads the whole list - listlen -2'],
                'no int'       => [[], ['listlen' => (string) PHP_INT_MAX, 'from' => '2'], 'view ' . self::LIST . ': the listing reads the whole list - listlen too long'],
            ];
        }

        /** ?debug=2: one line per listing - which path, and why not the top */
        #[DataProvider('debugLines')]
        public function test_debugLine_namesPathAndWhyNot(array $view, array $param, string $line): void
        {
            $this->items(7);
            self::views($view);
            $debug = self::recordDebug(2);
            self::show($param);

            self::assertSame([$line], array_map(static fn(array $s): string => $s[1][0], $debug->said('log', 'view ' . self::LIST . ': the listing')));
        }

        /**
         * ?debug=64 runs the whole query too, with the top answered by $top
         * @param Closure(list<array<string, string>>): list<array<string, string>> $top the rows of the whole list => the rows of the top
         */
        private function checkedTop(Closure $top): object
        {
            $this->items(7);
            RecordingDb::$answer = function (string $sql) use ($top): array {
                $rows = $this->db->answerWithContent($sql);
                return (str_contains($sql, ' as itemid') && str_contains($sql, ' LIMIT ')) ? $top($rows) : $rows;
            };
            $debug = self::recordDebug(64);
            self::show([]);
            self::assertCount(1, array_filter($debug->said('log', 'listing top '), static fn(array $s): bool => (bool) preg_match('/^listing top \d/', $s[1][0])), 'the times of both queries');
            return $debug;
        }

        public function test_debugCheck_silentWhenTopIsTheStart(): void
        {
            $debug = $this->checkedTop(static fn(array $rows): array => $rows);

            self::assertSame([], $debug->said('warn', 'listing top'));
            self::assertSame([], $debug->said('log', 'listing top differs'));
            self::assertMatchesRegularExpression('/^listing top \d+\.\d{4} s, whole list \d+\.\d{4} s \(7 items\)$/', $debug->said('log', 'listing top ')[0][1][0]);
        }

        public function test_debugCheck_warnsWhenTopIsNotInTheWholeList(): void
        {
            $foreign = 'f0000000000000000000000000000001';
            $debug   = $this->checkedTop(static fn(array $rows): array => [['itemid' => hex2bin($foreign)], ...array_slice($rows, 1)]);

            self::assertSame([['warn', ['listing top is not in the whole list', [$foreign, self::item(2), self::item(3)], [self::item(1), self::item(2), self::item(3)]]]], $debug->said('warn', 'listing top'));
        }

        public function test_debugCheck_notesAnotherOrderOfTies(): void
        {
            $debug = $this->checkedTop(static fn(array $rows): array => [$rows[1], $rows[0], ...array_slice($rows, 2)]);

            self::assertSame([], $debug->said('warn', 'listing top'));
            self::assertSame([['log', ['listing top differs from the start of the whole list', [self::item(2), self::item(1), self::item(3)], [self::item(1), self::item(2), self::item(3)]]]], $debug->said('log', 'listing top differs'));
        }

        /** the outer listing counts its own items, the listing in its row its own - whatever runs between */
        public function test_nestedViews_eachKeepsOwnCount(): void
        {
            $this->items(7);
            foreach ([1, 2] as $i) {
                $this->db->item(self::item($i, self::SLICE2), self::SLICE2, ['publish_date' => time() - $i * 3600], ['headline........' => ["s$i"]]);
            }
            self::views(['odd' => '<li>_#HEADLINE _#FOUND___ {view.php?vid=' . self::INNER . '}</li>']);
            $row = static fn(int $i): string => "<li>h$i found 7 (2)</li>";

            self::assertSame('<ul>' . $row(1) . $row(2) . $row(3) . '</ul>', self::show([]));
            self::assertTrue(self::readTop());
            $counted = array_filter(self::idSelects(), static fn(string $sql): bool => str_contains($sql, '0x' . self::SLICE) && !str_contains($sql, ' LIMIT '));
            self::assertCount(1, $counted, 'the outer listing counted once');
        }

        /** a listing the top cannot shorten - the order by a field of `content` keeps the join - asks what it asked before */
        public function test_wholeList_sameStatementsAsBefore(): void
        {
            $this->items(7);
            self::views(['order1' => 'headline........', 'o1_direction' => '0']);
            $asked = static fn(): array => array_map(static fn(string $sql): string => (string) preg_replace("/'\\d{10}'/", "'NOW'", $sql), RecordingDb::$log);

            self::assertSame('<ul><li>h1</li><li>h2</li><li>h3</li></ul>', self::show([]));
            $with_top = $asked();
            RecordingDb::$log = [];
            self::show([], false);
            self::assertSame($with_top, $asked());
            self::assertCount(1, self::idSelects());
            // the join is written over several lines
            self::assertSame(
                "SELECT DISTINCT item.id as itemid FROM item LEFT JOIN content as c0 ON (c0.item_id=item.id AND (c0.field_id='headline........' OR c0.field_id is NULL)) WHERE item.slice_id = 0x" . self::SLICE . " AND item.status_code=1 AND item.publish_date <= 'NOW' AND item.expiry_date > 'NOW' ORDER BY c0.text -- AA slice: " . self::SLICE,
                (string) preg_replace(["/'\\d{10}'/", '/\\s+/'], ["'NOW'", ' '], self::idSelects()[0]),
            );
        }
    }
}
