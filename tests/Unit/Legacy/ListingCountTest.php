<?php

declare(strict_types=1);

/**
 * The item count of a listing (_#ID_COUNT, {scroller}) when the listing read only its first rows: the count is
 * a ListCount in $GLOBALS['QueryIDsCount'], counted by the whole query when a template first asks for it -
 * a template which never asks runs no such query. Every reader gets the number it got before:
 *  - _#ID_COUNT of the listing's own aliases: the count found when the listing was made (a known count stays
 *    the literal alias f__:<n>);
 *  - {scroller}: the ids of the listing, or the whole count when view.php hands it over (countLater());
 *  - f_e:itemcount (the slice alias _#ID_COUNT, in the rows of a listing of several slices): the global when
 *    expanded, so after a nested view its count.
 * Counting never writes the global - a nested query may have set it meanwhile.
 */

namespace {
    /** a row which runs a query of its own - a nested view - as f_u of an installation would */
    function usr_test_listing_nested_query(array $content, string $col, string $param): string
    {
        $GLOBALS['QueryIDsCount'] = 4;
        return '';
    }
}

namespace Tests\Unit\Legacy {
    use AA\View\ListCount;
    use AA_Alias;
    use AA_Aliases;
    use AA_Item;
    use Closure;
    use itemview;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;
    use zids;

    final class ListingCountTest extends TestCase
    {
        private const SLICE_A = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
        private const SLICE_B = 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2';

        /** how many times the pending count of the test was counted */
        private int $counted = 0;

        public static function setUpBeforeClass(): void
        {
            foreach (['DEFAULT_LANG_INCLUDE' => 'en-utf8_news_lang.php', 'SCROLLER_LENGTH' => 3] as $name => $value) {   // of include/config.php
                if (!defined($name)) {
                    define($name, $value);
                }
            }
            // loading locsess.php warns about the missing web request
            set_error_handler(static fn(): bool => true);
            try {
                require_once __DIR__ . '/../fixtures/util_shims.php';
                require_once __DIR__ . '/fixtures/store_fixtures.php';
            } finally {
                restore_error_handler();
            }
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            $this->counted = 0;
        }

        protected function tearDown(): void
        {
            foreach (['QueryIDsCount', 'QueryIDsIndex', 'QueryIDsPageIndex', 'QueryIDsGroupIndex', 'QueryIDsItemGroupIndex'] as $global) {
                unset($GLOBALS[$global]);
            }
            $GLOBALS['spareDBs'] = [];
            RecordingDb::reset();
        }

        /** a count the whole query would give - counted on the first read */
        private function pending(int $count): ListCount
        {
            return ListCount::later(function () use ($count): int {
                ++$this->counted;
                return $count;
            });
        }

        /** the ids 1..$count */
        private static function ids(int $count): zids
        {
            return new zids($count ? array_map('strval', range(1, $count)) : [], 's');
        }

        /** content of each asked item - its headline names it; odd ids in one slice, even in another */
        private static function content(zids $zids): array
        {
            $content = [];
            foreach ($zids->shortids() as $id) {
                $content[$id] = [
                    'headline........' => [['value' => "h$id", 'flag' => 0]],
                    'slice_id........' => [['value' => pack_id(((int) $id % 2) ? self::SLICE_A : self::SLICE_B), 'flag' => 0]],
                ];
            }
            return $content;
        }

        /**
         * A listing of $rows rows of these ids, made while $GLOBALS['QueryIDsCount'] is $found.
         * @param array<string, mixed> $format parts of slice_info
         */
        private static function listing(zids $zids, int $rows, int|ListCount $found, array $format = []): itemview
        {
            $GLOBALS['QueryIDsCount'] = $found;
            $aliases = (new AA_Aliases())
                ->addAlias(new AA_Alias('_#HEADLINE', 'f_h', 'headline........'))
                ->addAlias(new AA_Alias('_#FOUND___', 'f_t:found _#ID_COUNT', 'id..............'));
            $slice_info = $format + [
                'vid'             => 9500,
                'group_by'        => '',
                'selected_item'   => '',
                'banners'         => [],
                'compact_top'     => '[',
                'odd_row_format'  => '<_#HEADLINE>',
                'even_row_format' => '',
                'even_odd_differ' => '',
                'row_delimiter'   => '|',
                'compact_remove'  => '',
                'compact_bottom'  => ']',
                'category_top'    => '',
                'category_format' => '',
                'category_bottom' => '',
            ];
            return (new itemview($slice_info, $aliases, $zids, 0, $rows))
                ->setContentFunct([static fn(zids $asked, mixed $param): array => self::content($asked), null]);
        }

        /** get_output() of a compact listing, without the notices of its legacy code about unset variables */
        private static function render(itemview $listing): string
        {
            set_error_handler(static fn(int $no, string $msg, string $file): bool => str_ends_with($file, '/include/itemview.php'), E_WARNING);
            try {
                return $listing->get_output('view');
            } finally {
                restore_error_handler();
            }
        }

        private static function idCountAlias(itemview $listing): string
        {
            $aliases = Closure::bind(fn(): AA_Aliases => $this->aa_aliases, $listing, itemview::class)();
            return $aliases->getAlias('_#ID_COUNT')->getFuncDef();
        }

        /** f_e:itemcount of an item with no listing */
        private static function itemcount(): string
        {
            return (new AA_Item(null, new AA_Aliases()))->f_e('id..............', 'itemcount');
        }

        /** @return array<string, array{int|ListCount, string}> */
        public static function knownCounts(): array
        {
            return [
                'number'       => [7, 'f__:7'],
                'zero'         => [0, 'f__: 0'],
                'known object' => [ListCount::known(7), 'f__:7'],
                'known zero'   => [ListCount::known(0), 'f__: 0'],
            ];
        }

        #[DataProvider('knownCounts')]
        public function test_idCount_knownStaysLiteralAlias(int|ListCount $found, string $alias): void
        {
            $listing = self::listing(self::ids(3), 2, $found);

            self::assertSame($alias, self::idCountAlias($listing));
        }

        public function test_idCount_laterIsNotCountedUnlessUsed(): void
        {
            $count   = $this->pending(50);
            $listing = self::listing(self::ids(3), 2, $count)->countLater($count);

            self::assertSame('[<h1>|<h2>]', self::render($listing));
            self::assertSame(0, $this->counted);
            self::assertSame($count, $GLOBALS['QueryIDsCount']);
        }

        /** @return array<string, array{int, string}> count of the whole query, as printed */
        public static function laterCounts(): array
        {
            return [
                'some' => [5, '5'],
                'none' => [0, ' 0'],    // a listing of no item knows its count; printed as a known zero would be
            ];
        }

        #[DataProvider('laterCounts')]
        public function test_idCount_laterCountedOnce(int $whole, string $printed): void
        {
            $count   = $this->pending($whole);
            $listing = self::listing(self::ids(2), 2, $count, [
                'compact_top'    => 'top _#ID_COUNT [',
                'odd_row_format' => '<_#ID_COUNT>',
                'compact_bottom' => '] _#ID_COUNT{scroller}',
            ])->countLater($count);

            $out = self::render($listing);

            self::assertStringStartsWith("top $printed [<$printed>|<$printed>] $printed", $out);
            self::assertSame(1, $this->counted);
            self::assertSame($whole, $listing->idcount());
            if ($whole) {
                self::assertStringContainsString('>3</a>', $out, 'pages 1 to 3 of 5 items');
                self::assertStringNotContainsString('>4</a>', $out);
            }
        }

        /** {scroller} of a listing whose ids are only its first rows pages by the whole count */
        public function test_scroller_pagesByTheWholeCount(): void
        {
            $format = ['compact_bottom' => ']{scroller}'];
            $whole  = self::listing(self::ids(5), 2, 5, $format);
            $count  = $this->pending(5);
            $cut    = self::listing(self::ids(2), 2, $count, $format)->countLater($count);

            self::assertSame(self::render($whole), self::render($cut));
        }

        public function test_idCount_throughNestedAlias(): void
        {
            $listing = self::listing(self::ids(2), 2, $this->pending(50), ['odd_row_format' => '<_#FOUND___>']);
            self::assertSame(0, $this->counted, 'not counted by making the listing');

            self::assertSame('[<found 50>|<found 50>]', self::render($listing));
            self::assertSame(1, $this->counted);
        }

        /** rows of a listing of several slices take the aliases of their slice - _#ID_COUNT of a slice is f_e:itemcount */
        public function test_idCount_inMultiSliceRowsIsTheGlobalWhenExpanded(): void
        {
            $slice_aliases = static fn(): AA_Aliases => (new AA_Aliases())
                ->addAlias(new AA_Alias('_#ID_COUNT', 'f_e:itemcount', 'id..............'))
                ->addAlias(new AA_Alias('_#NESTED__', 'f_u:usr_test_listing_nested_query', 'id..............'));
            $listing = self::listing(self::ids(3), 3, $this->pending(50), [
                'compact_top'     => 'top _#ID_COUNT [',
                'odd_row_format'  => '<_#ID_COUNT>',
                'even_row_format' => '(_#NESTED__)',
                'even_odd_differ' => '1',
                'compact_bottom'  => '] _#ID_COUNT',
            ])->setMultiAliases([self::SLICE_A => $slice_aliases(), self::SLICE_B => $slice_aliases()]);
            self::assertSame(0, $this->counted, 'not counted by making the listing');

            // the second row runs a query - the rows after it and compact_bottom (expanded with the aliases of the
            // last row) print its count
            self::assertSame('top 50 [<50>|()|<4>] 4', self::render($listing));
            self::assertSame(1, $this->counted);
            self::assertSame(4, $GLOBALS['QueryIDsCount']);
        }

        /** a poll, a discussion or a listing of objects in a row - made while the count of the outer listing is pending */
        public function test_foreignListingWhilePending_keepsOwnIdcount(): void
        {
            $listing = self::listing(self::ids(5), 2, $this->pending(50), [
                'compact_top'    => 'top _#ID_COUNT [',
                'compact_bottom' => ']{scroller}',
            ]);

            self::assertSame(0, $this->counted, 'not counted by making the listing');
            self::assertSame(5, $listing->idcount());
            $out = self::render($listing);
            self::assertStringStartsWith('top 50 [', $out);
            self::assertStringContainsString('>3</a>', $out, 'pages 1 to 3 of its own 5 items');
            self::assertStringNotContainsString('>4</a>', $out);
            self::assertSame(1, $this->counted);
        }

        public function test_pendingCount_castsToItsNumber(): void
        {
            $count = $this->pending(12);

            self::assertFalse($count->isKnown());
            self::assertSame('12', (string) $count);
            self::assertSame(12, (int) (string) $count);
            self::assertTrue($count->isKnown());
            self::assertSame(1, $this->counted);
        }

        /** @return array<string, array{?int, string}> */
        public static function globals(): array
        {
            return [
                'some'  => [7, '7'],
                'zero'  => [0, '0'],
                'unset' => [null, ''],
            ];
        }

        #[DataProvider('globals')]
        public function test_itemcount_isTheGlobalWhenExpanded(?int $found, string $printed): void
        {
            if ($found !== null) {
                $GLOBALS['QueryIDsCount'] = $found;
            }

            self::assertSame($printed, self::itemcount());
        }

        public function test_itemcount_readsPendingCount(): void
        {
            $count = $this->pending(12);
            $GLOBALS['QueryIDsCount'] = $count;

            self::assertSame('12', self::itemcount());
            self::assertSame('12', self::itemcount());
            self::assertSame(1, $this->counted);
            self::assertSame($count, $GLOBALS['QueryIDsCount']);
        }

        public function test_itemcount_afterLaterQueryIsThatQuerysCount(): void
        {
            $GLOBALS['QueryIDsCount'] = $this->pending(12);
            $GLOBALS['QueryIDsCount'] = 4;   // a nested view

            self::assertSame('4', self::itemcount());
            self::assertSame(0, $this->counted);
        }

        public function test_countingOuterListingKeepsGlobalOfNestedQuery(): void
        {
            $outer = self::listing(self::ids(2), 2, $this->pending(50), ['compact_top' => 'top _#ID_COUNT [']);
            $GLOBALS['QueryIDsCount'] = 4;   // a nested view ran before the outer listing expands its count

            self::assertStringStartsWith('top 50 [', self::render($outer));
            self::assertSame(1, $this->counted);
            self::assertSame(4, $GLOBALS['QueryIDsCount']);
        }
    }
}
