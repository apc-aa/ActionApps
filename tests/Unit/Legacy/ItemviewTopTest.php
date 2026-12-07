<?php

declare(strict_types=1);

namespace Tests\Unit\Legacy;

use AA;
use AA\Security\ViewSlices;
use AA\View\ListCount;
use AA_Alias;
use AA_Aliases;
use AA_View;
use AA_Views;
use Closure;
use itemview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;
use zids;

/**
 * A compact listing (itemview::get_output()) reads of its ids only the positions it shows and their count only to
 * compare it with those positions; the count of the whole result comes from $GLOBALS['QueryIDsCount']. So a list
 * of ids cut right after the last shown row gives the same output as the whole list.
 */
final class ItemviewTopTest extends TestCase
{
    /** @var list<int> views this test put into AA_Views */
    private array $fake_views = [];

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
            require_once __DIR__ . '/fixtures/store_fixtures.php';   // RecordingDb - a banner view logs its first use
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        RecordingDb::reset();
        $GLOBALS['spareDBs'] = [new RecordingDb()];
    }

    /** AA_Views and the globals of a listing live for the whole request - what a test put there must not reach the next one */
    protected function tearDown(): void
    {
        $vids = $this->fake_views;
        Closure::bind(function () use ($vids): void {
            foreach ($vids as $vid) {
                unset($this->a[$vid]);
            }
        }, AA_Views::singleton(), AA_Views::class)();
        foreach (['QueryIDsCount', 'QueryIDsIndex', 'QueryIDsPageIndex', 'QueryIDsGroupIndex', 'QueryIDsItemGroupIndex'] as $global) {
            unset($GLOBALS[$global]);
        }
        $GLOBALS['spareDBs'] = [];
        RecordingDb::reset();
        $this->setRequestGate(null);
    }

    private function setRequestGate(?ViewSlices $gate): void
    {
        Closure::bind(static function () use ($gate): void {
            self::$request = $gate;
        }, null, ViewSlices::class)();
    }

    /** the ids 1..$count, as the database would have found them */
    private static function ids(int $count): zids
    {
        return new zids($count ? array_map('strval', range(1, $count)) : [], 's');
    }

    /** content of each asked item - its headline names it, so a row shows which item it is */
    private static function content(zids $zids): array
    {
        $content = [];
        foreach ($zids->shortids() as $id) {
            $content[$id] = ['headline........' => [['value' => "h$id", 'flag' => 0]]];
        }
        return $content;
    }

    /**
     * A listing of these ids from the row $from, $rows long; $GLOBALS['QueryIDsCount'] is the count of the whole
     * result, as QueryZids() leaves it.
     * @param array<string, mixed> $format parts of slice_info
     */
    private static function listing(zids $zids, int $from, int $rows, int $found, array $format = []): itemview
    {
        $GLOBALS['QueryIDsCount'] = $found;
        $aliases = (new AA_Aliases())
            ->addAlias(new AA_Alias('_#HEADLINE', 'f_h', 'headline........'))
            ->addAlias(new AA_Alias('_#ITEMINDX', 'f_e:itemindex', 'id..............'))
            ->addAlias(new AA_Alias('_#PAGEINDX', 'f_e:pageindex', 'id..............'));
        $slice_info = $format + [
            'vid'             => 9400,
            'group_by'        => '',
            'selected_item'   => '',
            'banners'         => [],
            'compact_top'     => '[',
            'odd_row_format'  => '<_#HEADLINE>',
            'even_row_format' => '(_#HEADLINE)',
            'even_odd_differ' => '1',
            'row_delimiter'   => '|',
            'compact_remove'  => '',
            'compact_bottom'  => ']',
            'category_top'    => '',
            'category_format' => '',
            'category_bottom' => '',
        ];
        return (new itemview($slice_info, $aliases, $zids, $from, $rows))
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

    /**
     * @param array<string, mixed> $format
     * @return array{string, string} the output of the listing of the whole list and of the list cut after its last shown row
     */
    private static function wholeAndCut(int $items, int $from, int $rows, array $format = []): array
    {
        return [
            self::render(self::listing(self::ids($items), $from, $rows, $items, $format)),
            self::render(self::listing(self::ids(min($items, $from + $rows)), $from, $rows, $items, $format)),
        ];
    }

    /** a static view in AA_Views' cache which prints $text - a banner without database */
    private function fakeStaticView(int $vid, string $text): void
    {
        $this->fake_views[] = $vid;
        $view = new AA_View($vid, ['id' => (string) $vid, 'type' => 'static', 'slice_id' => pack_id(str_repeat('b', 32)), 'deleted' => '0', 'flag' => '0', 'odd' => $text]);
        Closure::bind(function () use ($vid, $view): void {
            $this->a[$vid] = $view;
        }, AA_Views::singleton(), AA_Views::class)();
    }

    /** @return array<string, array{int, int, int}> items found, first row shown, rows */
    public static function cuts(): array
    {
        $cases = [];
        foreach ([0, 2] as $from) {
            foreach ([1, 3, 30] as $rows) {
                $shown = $from + $rows;
                foreach (['more' => $shown + 2, 'exactly' => $shown, 'fewer' => $shown - 1] as $name => $items) {
                    $cases["from $from, $rows rows, $name items"] = [$items, $from, $rows];
                }
            }
        }
        return $cases;
    }

    #[DataProvider('cuts')]
    public function test_output_sameForListCutAfterShownRows(int $items, int $from, int $rows): void
    {
        $format = ['compact_top' => 'top _#ID_COUNT [', 'compact_bottom' => '] _#ID_COUNT bottom'];

        [$whole, $cut] = self::wholeAndCut($items, $from, $rows, $format);

        self::assertSame($whole, $cut);
        $shown = max(0, min($rows, $items - $from));
        self::assertSame($shown, substr_count($whole, '<') + substr_count($whole, '('), 'a row for each item shown');
        self::assertSame(max(0, $shown - 1), substr_count($whole, '|'), 'a delimiter between the rows');
        $count = $items ?: ' 0';
        self::assertStringStartsWith("top $count [", $whole);
        self::assertStringEndsWith("] $count bottom", $whole);
    }

    /** @return array<string, array{int, int, bool}> items found, first row shown, banners chosen by the URL */
    public static function bannerCuts(): array
    {
        $cases = [];
        foreach (['template' => false, 'url' => true] as $by => $from_request) {
            $cases["more items, $by"]          = [7, 0, $from_request];
            $cases["more items, from 2, $by"]  = [9, 2, $from_request];
            $cases["fewer items, $by"]         = [2, 0, $from_request];   // the banner past the last item is drawn too
            $cases["fewer items, from 2, $by"] = [3, 2, $from_request];
        }
        return $cases;
    }

    /** a banner is drawn before each row and once past the last item, never at the position of listlen or past the rows */
    #[DataProvider('bannerCuts')]
    public function test_banners_sameForListCutAfterShownRows(int $items, int $from, bool $from_request): void
    {
        $rows    = 3;
        $banners = [];
        foreach ([0, 1, 2, $rows, 9] as $pos) {
            $this->fakeStaticView(9410 + $pos, "#b$pos#");
            $banners[$pos] = 'vid=' . (9410 + $pos);
        }
        // the banners the URL chose are decided first (itemview::decideBanners()) - by the count of the ids too
        $this->setRequestGate(new ViewSlices(
            static fn(): array => [],
            static fn(string $slice_id): bool => true,
            static fn(array $ids): array => $ids,
            static fn(zids $zids): array => [],
            static fn(string $selector): bool => true,
        ));
        $context = [AA::$site_id, AA::$module_id, AA::$slice_id];

        try {
            [$whole, $cut] = self::wholeAndCut($items, $from, $rows, ['banners' => $banners, 'banners_from_request' => $from_request]);
        } finally {
            [AA::$site_id, AA::$module_id, AA::$slice_id] = $context;
        }

        self::assertSame($whole, $cut);
        // the banner of position 0 goes before compact_top, which then replaces the output so far
        $drawn = range(1, min($rows - 1, $items - $from));
        self::assertSame(array_map(static fn(int $pos): string => "#b$pos#", $drawn), preg_match_all('/#b\d#/', $whole, $m) ? $m[0] : []);
    }

    /** _#ITEMINDX counts from the first item found, _#PAGEINDX from the first row shown */
    public function test_itemIndexAliases_sameForCutList(): void
    {
        $format = ['odd_row_format' => '<_#ITEMINDX/_#PAGEINDX>', 'even_odd_differ' => ''];

        [$whole, $cut] = self::wholeAndCut(10, 2, 3, $format);

        self::assertSame('[<2/0>|<3/1>|<4/2>]', $whole);
        self::assertSame($whole, $cut);
    }

    /** @return array<string, array{int, string}> count found, as printed */
    public static function counts(): array
    {
        return [
            'some' => [7, '7'],
            'none' => [0, ' 0'],
        ];
    }

    /** _#ID_COUNT of the listing is the count found when the listing was made - a nested view changes the global later */
    #[DataProvider('counts')]
    public function test_idCount_isTheGlobalAtConstruction(int $found, string $printed): void
    {
        $listing = self::listing(self::ids(2), 0, 5, $found, [
            'compact_top'     => 'top _#ID_COUNT [',
            'odd_row_format'  => '<_#ID_COUNT>',
            'even_odd_differ' => '',
            'compact_bottom'  => '] _#ID_COUNT bottom',
        ]);
        $GLOBALS['QueryIDsCount'] = 99;

        self::assertSame("top $printed [<$printed>|<$printed>] $printed bottom", self::render($listing));
    }

    /** {scroller} pages by idcount() - the ids the listing got, not the count found, unless the listing was told
     *  its ids are only the first rows of the whole count (countLater()) */
    public function test_scroller_readsIdcount(): void
    {
        $format = ['compact_bottom' => ']{scroller}'];

        $whole   = self::listing(self::ids(5), 0, 2, 5, $format);
        $cut     = self::listing(self::ids(2), 0, 2, 5, $format);
        $counted = self::listing(self::ids(2), 0, 2, 5, $format)->countLater(ListCount::known(5));

        self::assertSame(5, $whole->idcount());
        self::assertSame(2, $cut->idcount());
        self::assertSame(5, $counted->idcount());
        $pages = self::render($whole);
        self::assertStringContainsString('>3</a>', $pages, 'pages 1 to 3 of 5 items');
        self::assertStringNotContainsString('>4</a>', $pages);
        self::assertStringEndsWith(']', self::render($cut), 'one page - no scroller');
        self::assertSame($pages, self::render($counted));
    }
}
