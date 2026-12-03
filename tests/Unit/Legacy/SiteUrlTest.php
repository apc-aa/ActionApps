<?php

declare(strict_types=1);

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
        'CACHE_TTL'       => 600,
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA_Module_Site;
    use AA_Modulesettings_Site;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * A site is found by the host of the request (AA_Module_Site::getIdFromUrl()): its URL or one of its
     * Alternate URLs. Two sites with one address would answer for each other, so a site may not take an
     * address another site answers to.
     */
    final class SiteUrlTest extends TestCase
    {
        private const MINE  = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        private const OTHER = 'cccccccccccccccccccccccccccccccc';

        private mixed $dbs  = null;
        private mixed $host = null;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../../../include/mgettext.php';
        }

        protected function setUp(): void
        {
            $this->dbs  = $GLOBALS['spareDBs'] ?? null;
            $this->host = $_SERVER['HTTP_HOST'] ?? null;
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = $this->dbs;
            if ($this->host === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $this->host;
            }
            RecordingDb::reset();
        }

        /** the sites of the "database": $by_url by the URL of the module, $by_alternate by an Alternate URL -
         *  both answer only a query for the address https://taken.example/ */
        private static function sites(array $by_url, array $by_alternate): void
        {
            RecordingDb::$answer = static fn(string $sql): array => match (true) {
                !str_contains($sql, "'https://taken.example/'") => [],
                str_contains($sql, 'FROM `module`')             => array_map(static fn(string $id): array => ['unpackid' => $id], $by_url),
                str_contains($sql, 'FROM `object_text`')        => array_map(static fn(string $id): array => ['mid' => $id], $by_alternate),
                default                                         => [],
            };
        }

        // ------------------------------------------------------------- the lookup by the host of the request

        /** @return array<string, array{string, list<string>, list<string>, string|false}> */
        public static function lookups(): array
        {
            return [
                'by the URL of the site'          => ['taken.example', [self::OTHER], [], self::OTHER],
                'www. or not is one site'         => ['www.taken.example', [self::OTHER], [], self::OTHER],
                'the default port of a proxy'     => ['taken.example:443', [self::OTHER], [], self::OTHER],
                'another port is another address' => ['taken.example:8443', [self::OTHER], [], false],
                'the URL wins over an alternate'  => ['taken.example', [self::OTHER], [self::MINE], self::OTHER],
                'by an Alternate URL'             => ['taken.example', [], [self::MINE], self::MINE],
                'no site of the host'             => ['free.example', [self::OTHER], [self::MINE], false],
            ];
        }

        #[DataProvider('lookups')]
        public function test_getIdFromUrl_theSiteOfTheHost(string $host, array $by_url, array $by_alternate, string|false $site): void
        {
            self::sites($by_url, $by_alternate);
            $_SERVER['HTTP_HOST'] = $host;

            self::assertSame($site, AA_Module_Site::getIdFromUrl());
        }

        public function test_getIdFromUrl_asksForLiveSitesAndEveryFormOfTheAddress(): void
        {
            self::sites([], []);
            $_SERVER['HTTP_HOST'] = 'taken.example';

            AA_Module_Site::getIdFromUrl();

            $sql = implode("\n", RecordingDb::$log);
            self::assertStringContainsString("type = 'W'", $sql);
            self::assertStringContainsString('deleted = 0', $sql);
            foreach (['http://taken.example/', 'https://taken.example', 'http://www.taken.example', 'https://www.taken.example/'] as $url) {
                self::assertStringContainsString("'$url'", $sql);
            }
            self::assertStringContainsString("o1.property = 'alternate_url'", $sql);
            // an Alternate URL counts only with its site alive - the settings of a deleted site may stay behind
            self::assertStringContainsString('m.id = UNHEX(`o3`.`value`)', $sql);
            self::assertStringContainsString("m.type = 'W'", $sql);
            self::assertStringContainsString('m.deleted = 0', $sql);
        }

        // ------------------------------------------------------------- an address another site answers to

        /** @return array<string, array{list<string>, string, list<string>, list<string>, ?string}> */
        public static function addresses(): array
        {
            return [
                'the URL of another site'              => [['https://taken.example/'], self::MINE, [self::OTHER], [], 'https://taken.example/'],
                'another form of the same host'        => [[' http://WWW.Taken.example '], self::MINE, [self::OTHER], [], 'http://WWW.Taken.example'],
                'an Alternate URL of another site'     => [['https://taken.example'], self::MINE, [], [self::OTHER], 'https://taken.example'],
                'a new site has no address yet'        => [['https://taken.example/'], '', [self::OTHER], [], 'https://taken.example/'],
                'the second of the addresses'          => [['https://free.example', 'https://taken.example'], self::MINE, [self::OTHER], [], 'https://taken.example'],
                'the own URL and Alternate URL'        => [['https://taken.example/'], self::MINE, [self::MINE], [self::MINE], null],
                'the own id in capitals'               => [['https://taken.example/'], strtoupper(self::MINE), [self::MINE], [], null],
                'a host no site has'                   => [['https://free.example/'], self::MINE, [self::OTHER], [self::OTHER], null],
                'an address with a path finds no site' => [['https://taken.example/sub/'], self::MINE, [self::OTHER], [], null],
                'no scheme finds no site'              => [['taken.example'], self::MINE, [self::OTHER], [], null],
                'empty and broken values'              => [['', 'http://', 'nonsense'], self::MINE, [self::OTHER], [], null],
            ];
        }

        #[DataProvider('addresses')]
        public function test_takenUrl_theAddressAnotherSiteAnswersTo(array $urls, string $site, array $by_url, array $by_alternate, ?string $taken): void
        {
            self::sites($by_url, $by_alternate);

            self::assertSame($taken, AA_Module_Site::takenUrl($urls, $site));
        }

        /** a host with a port is looked up with it - as the request would be */
        public function test_takenUrl_thePortBelongsToTheHost(): void
        {
            RecordingDb::$answer = static fn(string $sql): array => (str_contains($sql, "'https://taken.example:8443/'") && str_contains($sql, 'FROM `module`')) ? [['unpackid' => self::OTHER]] : [];

            self::assertSame('https://taken.example:8443', AA_Module_Site::takenUrl(['https://taken.example:8443'], self::MINE));
            self::assertNull(AA_Module_Site::takenUrl(['https://taken.example'], self::MINE));
        }

        public function test_hostUrls_everyFormOfTheAddress(): void
        {
            $urls = ['http://taken.example/', 'https://taken.example/', 'http://taken.example', 'https://taken.example',
                'http://www.taken.example/', 'https://www.taken.example/', 'http://www.taken.example', 'https://www.taken.example'];

            self::assertSame($urls, AA_Module_Site::hostUrls('Taken.Example'));
            self::assertEqualsCanonicalizing($urls, AA_Module_Site::hostUrls('www.taken.example'));
        }

        /** the Alternate URLs come with the settings form of the site */
        public function test_settingsForm_refusesAnAlternateUrlOfAnotherSite(): void
        {
            self::sites([self::OTHER], []);
            $settings = new AA_Modulesettings_Site();
            $settings->setNew('dddddddddddddddddddddddddddddddd', self::MINE);

            $settings->setProperty('alternate_url', ['', 'https://free.example']);
            self::assertNull($settings->formRefusal());

            $settings->setProperty('alternate_url', ['https://free.example', 'https://taken.example/']);
            self::assertStringContainsString('https://taken.example/', (string) $settings->formRefusal());
        }

        /** @return array<string, array{string, bool}> */
        public static function alternateUrls(): array
        {
            return [
                'with the scheme'                => ['https://www.free.example', true],
                'with the slash and a port'      => ['http://free.example:8080/', true],
                'the host alone'                 => ['Free-2.example', true],
                'spaces around'                  => ['  https://free.example ', true],
                'empty'                          => ['', true],
                'a path'                         => ['https://free.example/sub/', false],
                'an accented letter in the scheme' => ["h\u{0165}tps://free.example", false],
                'a fullwidth colon'              => ["https\u{FF1A}//free.example", false],
                'a national domain not in punycode' => ["https://\u{010D}esko.example", false],
                'a tab at the end'               => ["https://free.example\t", false],
                'a line break at the end'        => ["https://free.example\n", false],
                'a control character inside'     => ["https://free\x01.example", false],
                'credentials'                    => ['https://user@free.example', false],
            ];
        }

        /** the Alternate URLs are stored in a column compared by a collation: only plain addresses of a host go in */
        #[DataProvider('alternateUrls')]
        public function test_settingsForm_takesOnlyAPlainAddressOfAHost(string $url, bool $taken_in): void
        {
            self::sites([], []);
            $settings = new AA_Modulesettings_Site();
            $settings->setNew('dddddddddddddddddddddddddddddddd', self::MINE);
            $settings->setProperty('alternate_url', [$url]);

            self::assertSame($taken_in, $settings->formRefusal() === null);
        }
    }
}
