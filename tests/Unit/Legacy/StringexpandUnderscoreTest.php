<?php

declare(strict_types=1);

/**
 * {_#ALIAS} expands an alias at once; a bare {_} is just text in braces and must not warn.
 * {_:Name} looks the shortcut up in the sites of the current context, with their "Additional aliases".
 */

namespace Tests\Unit\Legacy;

use AA;
use AA_Module;
use AA_Module_Site;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

#[RunClassInSeparateProcess]
final class StringexpandUnderscoreTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // loading locsess.php warns about the missing web request
        set_error_handler(static fn(): bool => true);
        try {
            require_once __DIR__ . '/../fixtures/util_shims.php';
            require_once __DIR__ . '/fixtures/store_fixtures.php';
        } finally {
            restore_error_handler();
        }
        $GLOBALS['spareDBs'] = [new RecordingDb()];
    }

    public static function tearDownAfterClass(): void
    {
        $GLOBALS['spareDBs'] = [];
    }

    private const SLICE_A = 'aaaa1111aaaa1111aaaa1111aaaa1111';
    private const SLICE_B = 'bbbb1111bbbb1111bbbb1111bbbb1111';
    private const SITE_A  = 'aaaa2222aaaa2222aaaa2222aaaa2222';
    private const SITE_B  = 'bbbb2222bbbb2222bbbb2222bbbb2222';
    private const SITE_ADD = 'cccc2222cccc2222cccc2222cccc2222';

    /** @var AA_Module_Site[] */
    private array $sites = [];
    /** @var array<string, array<string, string>> shortcut name => site => its code */
    private static array $codes = [];

    protected function setUp(): void
    {
        RecordingDb::reset();
        self::$codes = [];
        // slice A belongs to site A, slice B to site B; the shortcuts come from self::$codes
        RecordingDb::$answer = static fn(string $sql): array => match (true) {
            str_contains($sql, 'relation.source_id') && str_contains($sql, self::SLICE_A) => [['unpackid' => self::SITE_A]],
            str_contains($sql, 'relation.source_id') && str_contains($sql, self::SLICE_B) => [['unpackid' => self::SITE_B]],
            str_contains($sql, "t1.property='aa_owner'") => self::shortcutRows($sql),
            str_starts_with($sql, 'SELECT value FROM `object_text`') => self::codeRows($sql),
            default => [],
        };
        $this->sites = [self::fakeSite(self::SITE_A, [self::SITE_ADD]), self::fakeSite(self::SITE_B, [])];
    }

    /** the shortcut objects the look-up finds - one object per name and site, its id is md5("<name>-<site>") */
    private static function shortcutRows(string $sql): array
    {
        $rows = [];
        foreach (self::$codes as $name => $by_site) {
            if (str_contains($sql, "'$name'")) {
                foreach (array_keys($by_site) as $site) {
                    if (str_contains($sql, $site)) {
                        $rows[] = ['objectid' => md5("$name-$site")];
                    }
                }
            }
        }
        return $rows;
    }

    private static function codeRows(string $sql): array
    {
        foreach (self::$codes as $name => $by_site) {
            foreach ($by_site as $site => $code) {
                if (str_contains($sql, md5("$name-$site"))) {
                    return [['value' => $code]];
                }
            }
        }
        return [];
    }

    /** a site with only its "Additional aliases" setting, in the module cache getModule() reads -
     *  declared here, after the config is loaded */
    private static function fakeSite(string $site_id, array $add_aliases): AA_Module_Site
    {
        return new class ($site_id, $add_aliases) extends AA_Module_Site {
            public function __construct(string $site_id, private array $add_aliases)
            {
                // no parent::__construct() - it would read the module from the database
                $this->module_id = $site_id;
                AA_Module::$_modules[$site_id] = $this;
            }

            public function forget(): void
            {
                unset(AA_Module::$_modules[$this->module_id]);
            }

            public function getProperty($prop)
            {
                return ($prop === 'add_aliases') ? $this->add_aliases : null;
            }
        };
    }

    protected function tearDown(): void
    {
        RecordingDb::reset();
        foreach ($this->sites as $site) {
            $site->forget();
        }
        AA::$site_id = AA::$slice_id = null;
    }

    /** the owners of the shortcut look-ups in the log, in order */
    private static function lookedUpOwners(): array
    {
        $owners = [];
        foreach (RecordingDb::$log as $sql) {
            if (str_contains($sql, "t1.property='aa_owner'")) {
                $owners[] = array_values(array_filter(
                    [self::SITE_A, self::SITE_B, self::SITE_ADD],
                    static fn(string $id): bool => str_contains($sql, $id),
                ));
            }
        }
        return $owners;
    }

    public function test_shortcut_outsideSite_ownSitesFirstThenAdditionalAliases(): void
    {
        AA::$slice_id = self::SLICE_A;
        AA::Un('{_:ShortcutOne}');
        self::assertSame([[self::SITE_A], [self::SITE_ADD]], self::lookedUpOwners());
    }

    public function test_shortcut_outsideSite_foundInAdditionalAliases(): void
    {
        self::$codes = ['ShortcutAdd' => [self::SITE_ADD => 'from additional']];
        AA::$slice_id = self::SLICE_A;
        self::assertSame('from additional', AA::Un('{_:ShortcutAdd}'));
    }

    public function test_shortcut_outsideSite_ownSiteWinsOverAdditionalAliases(): void
    {
        self::$codes = ['ShortcutBoth' => [self::SITE_A => 'own', self::SITE_ADD => 'additional']];
        AA::$slice_id = self::SLICE_A;
        self::assertSame('own', AA::Un('{_:ShortcutBoth}'));
        self::assertSame([[self::SITE_A]], self::lookedUpOwners());
    }

    public function test_shortcut_onSite_seesSiteWithAdditionalAliasesAtOnce(): void
    {
        AA::$site_id = self::SITE_A;
        AA::$slice_id = self::SLICE_B;
        AA::Un('{_:ShortcutTwo}');
        self::assertSame([[self::SITE_A, self::SITE_ADD]], self::lookedUpOwners());
    }

    public function test_shortcut_missing_notLookedUpAgain(): void
    {
        AA::$slice_id = self::SLICE_A;
        AA::Un('{_:ShortcutMissing:1}');
        AA::Un('{_:ShortcutMissing:2}');
        self::assertCount(2, self::lookedUpOwners());   // own sites + additional aliases, once
    }

    /** @return array<string, array{string, string}> */
    public static function sliceOrders(): array
    {
        return ['A then B' => [self::SLICE_A, self::SLICE_B], 'B then A' => [self::SLICE_B, self::SLICE_A]];
    }

    #[DataProvider('sliceOrders')]
    public function test_shortcut_sameNameInTwoSlices_eachGetsItsOwnSitesCode(string $first, string $second): void
    {
        $name = 'ShortcutPer' . $first[0];   // the cache lives for the whole process - a fresh name per case
        self::$codes = [$name => [self::SITE_A => 'code of A', self::SITE_B => 'code of B']];
        $expected = [self::SLICE_A => 'code of A', self::SLICE_B => 'code of B'];
        foreach ([$first, $second] as $slice_id) {
            AA::$slice_id = $slice_id;
            self::assertSame($expected[$slice_id], AA::Un('{_:' . $name . '}'));
        }
    }

    public function test_unalias_bareUnderscore_noWarning(): void
    {
        $warnings = [];
        set_error_handler(static function (int $no, string $msg, string $f = "", int $l = 0) use (&$warnings): bool {
            $warnings[] = "$msg @$f:$l";
            return true;
        });
        try {
            $out = AA::Un('a{_}b');
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
        self::assertSame('ab', $out);
    }
}
