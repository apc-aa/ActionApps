<?php

declare(strict_types=1);

// modules/alerts/util.php and the expansion need the constants include/config.php normally provides.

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
        'DEFAULT_LANG_INCLUDE' => 'en-utf8_news_lang.php',
        'CACHE_TTL'       => 600,
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA;
    use AA\Cache\PageCache;
    use AA_Stringexpand_Alerts;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\WithoutErrorHandler;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\FakeFields;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * {alerts} acts on URL parameters (aw confirms an e-mail, au unsubscribes). The key of a view.php page
     * does not hold them: a page from the cache would skip the action and the answer of one reader would
     * be stored as the page of everyone.
     */
    final class StringexpandAlertsCacheTest extends TestCase
    {
        private const SLICE  = '33333333333333333333333333333333';
        private const MODULE = '44444444444444444444444444444444';

        private ?PageCache $pagecache = null;
        private array $get = [];

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/stringexpand.php';
            (new FakeSlice(self::SLICE))->setFields(new FakeFields(self::SLICE, []));
        }

        protected function setUp(): void
        {
            $this->get       = $_GET;
            $this->pagecache = (new \ReflectionProperty(AA::class, 'pagecache'))->getValue();
            (new \ReflectionProperty(AA::class, 'pagecache'))->setValue(null, new PageCache(600));
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            // the collection of the module; no reader has the access code
            RecordingDb::$answer = static fn(string $sql): array => str_contains($sql, 'alerts_collection')
                ? [['module_id' => pack_id(self::MODULE), 'slice_id' => pack_id(self::SLICE)]]
                : [];
        }

        protected function tearDown(): void
        {
            $_GET = $this->get;
            (new \ReflectionProperty(AA::class, 'pagecache'))->setValue(null, $this->pagecache);
            $GLOBALS['spareDBs'] = [];
            RecordingDb::reset();
        }

        /** @return array<string, array{array<string, mixed>, bool}> */
        public static function requests(): array
        {
            return [
                'plain page'        => [[], false],
                'other parameters'  => [['vid' => '12', 'ac' => 'Abc12', 'c' => 'sQjwa'], false],
                'empty values'      => [['aw' => '', 'au' => ''], false],
                'confirmation'      => [['aw' => 'Abc12'], true],
                'unsubscribe'       => [['au' => 'Abc12', 'c' => 'sQjwa'], true],
                'one-click link'    => [['au' => 'Abc12', 'c' => 'sQjwa', 'one' => '1'], true],
                'an array is asked' => [['au' => ['x']], true],
            ];
        }

        #[DataProvider('requests')]
        public function test_actsOn(array $get, bool $acts): void
        {
            $this->assertSame($acts, AA_Stringexpand_Alerts::actsOn($get));
        }

        /** the request that makes {alerts} act never reads or stores the page */
        public function test_view_php_skips_the_cache_when_alerts_acts(): void
        {
            $src    = (string) file_get_contents(dirname(__DIR__, 3) . '/view.php');
            $bypass = strpos($src, "if (AA_Stringexpand_Alerts::actsOn(\$_GET)) {\n    \$nocache |= 1;");
            $read   = strpos($src, 'AA::Pagecache()->getPage($cache_key, $nocache & 1)');
            $this->assertNotFalse($bypass);
            $this->assertNotFalse($read);
            $this->assertLessThan($read, $bypass, 'decided before the cache is read');
            $this->assertStringContainsString('if (!$nocache and $cache_sids) {', $src, 'and nothing is stored');
        }

        /** jsview.php, discussion.php and the listing of slice.php build their keys the same way */
        public function test_jsview_discussion_and_slice_listing_skip_the_cache_read_too(): void
        {
            foreach (['jsview.php', 'discussion.php'] as $script) {
                $src    = (string) file_get_contents(dirname(__DIR__, 3) . "/$script");
                $bypass = strpos($src, "if (AA_Stringexpand_Alerts::actsOn(\$_GET)) {\n    \$nocache |= 1;");
                $this->assertNotFalse($bypass, $script);
                $this->assertLessThan(strpos($src, 'AA::Pagecache()->getPage($cache_key, $nocache & 1)'), $bypass, $script);
            }

            $itemview = (string) file_get_contents(dirname(__DIR__, 3) . '/include/itemview.php');
            $this->assertStringContainsString("!AA_Stringexpand_Alerts::actsOn(\$_GET) && (\$res = AA::Pagecache()->get(\$key))", $itemview);
        }

        /** expand() and actsOn() decide by the same test - a request that skips the cache is the one that acts */
        public function test_expand_and_actsOn_read_the_parameters_alike(): void
        {
            $src = (string) file_get_contents(dirname(__DIR__, 3) . '/include/stringexpand.php');
            $this->assertStringContainsString("if ((\$_GET['aw'] ?? '') !== '') {", $src);
            $this->assertStringContainsString("if ((\$_GET['au'] ?? '') !== '') {", $src);
            $this->assertTrue(AA_Stringexpand_Alerts::actsOn(['au' => '0']));
        }

        #[WithoutErrorHandler]   // the legacy item query reads unset globals (searchlib.php getSQLcomment())
        public function test_expand_confirmation_keeps_the_answer_out_of_the_cache(): void
        {
            $_GET = ['aw' => 'Abc12'];

            $this->assertSame('', (new AA_Stringexpand_Alerts([]))->expand(self::MODULE), 'no reader with the code - nothing confirmed');
            $this->assertTrue($this->nostore());
        }

        public function test_expand_plain_page_may_be_cached(): void
        {
            $_GET = [];

            $this->assertSame('', (new AA_Stringexpand_Alerts([]))->expand(self::MODULE));
            $this->assertFalse($this->nostore());
        }

        private function nostore(): bool
        {
            return (new \ReflectionProperty(PageCache::class, 'cache_nostore'))->getValue(AA::Pagecache());
        }
    }
}
