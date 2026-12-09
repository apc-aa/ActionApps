<?php

declare(strict_types=1);

// Record is an AA_Object (include/statestore.php), whose require chain needs the constants
// include/config.php normally provides.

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
        'AA_ID'           => '0123456789abcdef0123456789abcdef',
        'DB_TYPE'         => 'db_pdo:mysql',
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Credential {

    use AA\Credential\KeyPage;
    use AA\Credential\Level;
    use AA\Credential\Record;
    use AA\Credential\Scope;
    use AA\Credential\Service;
    use AA\Credential\Store;
    use AA\Util\Seal;
    use AA_Perm;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;
    use Tests\Unit\Credential\Fixtures\RecordDb;

    /**
     * The page Keys of services of a slice: it shows only the end of a key, and only to whom may manage
     * it; it stores only the services and keys the module offers, through Store, which checks the right.
     * AA_SECRET and the AA_APIKEY_* keys are constants, so each test runs in its own process.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class KeyPageTest extends TestCase
    {
        private const UID    = '42';
        private const MODULE = '1234567890abcdef1234567890abcdef';
        private const SITE   = 'abcdef0123456789abcdef0123456789';
        private const SITE_2 = 'fedcba9876543210fedcba9876543210';
        private const SITE_NAMES = [self::SITE => 'First web', self::SITE_2 => 'Second web'];
        private const KEY    = 'sk-example-page-key-0123456789';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
            require_once __DIR__ . '/fixtures/RecordDb.php';
        }

        protected function setUp(): void
        {
            TableDb::reset();
            TableDb::$answer = static fn(string $sql): ?array => str_contains($sql, 'AS unpackid')
                ? [['unpackid' => self::MODULE, 'type' => 'S'], ['unpackid' => self::SITE, 'type' => 'W']]
                : RecordDb::answer($sql);
            TableDb::$tables['module'] = [['id' => self::MODULE, 'type' => 'S', 'deleted' => 0], ['id' => self::SITE, 'type' => 'W', 'deleted' => 0]];
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb()];
            define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');

            class_exists(AA_Perm::class);   // CheckPerms() and the PS_* letters
            $GLOBALS['auth']           = new class (self::UID) {
                public function __construct(private readonly string $uid) {}

                public function getUid(): string
                {
                    return $this->uid;
                }
            };
            $GLOBALS['permission_uid'] = self::UID;
            $GLOBALS['permission_to']  = ['aa' => [AA_ID => ''], 'slice' => [self::MODULE => 'A', self::SITE => 'A']];
            $GLOBALS['r_superuser']    = [];
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            TableDb::reset();
            unset($GLOBALS['auth'], $GLOBALS['permission_uid'], $GLOBALS['permission_to'], $GLOBALS['r_superuser']);
        }

        /** @param list<string> $sites the websites of the module, the oldest first */
        private static function page(array $sites = [self::SITE]): KeyPage
        {
            return new KeyPage(Scope::ofModule(self::MODULE, static fn(): array => $sites), [
                new Service('pagetest', 'Example AI', 'Dictation', ['' => 'API key']),
                new Service('pagepair', 'Example stats', 'Visits', ['url' => 'Address', 'token' => 'Token']),
            ], self::UID, static fn(string $uid): string => "user $uid", static fn(string $module_id): string => self::SITE_NAMES[$module_id] ?? '');
        }

        /** @param array<string, mixed> $post @return array{0: list<string>, 1: list<string>} */
        private static function post(array $post): array
        {
            return self::page()->handle($post);
        }

        /** @param list<string> $sites @return array<string, mixed> the row of the service */
        private static function row(string $vendor, array $sites = [self::SITE]): array
        {
            foreach (self::page($sites)->rows() as $row) {
                if ($row['service']->vendor === $vendor) {
                    return $row;
                }
            }
            self::fail("no row of $vendor");
        }

        private static function key(string $vendor, string $context = ''): ?string
        {
            return Store::resolveFor(Scope::ofModule(self::MODULE, static fn(): array => [self::SITE]), $vendor, $context)?->reveal();
        }

        public function test_handle_storesAPostedKey(): void
        {
            [$done, $refused] = self::post(['key' => ['pagetest' => ['-' => self::KEY]], 'expires' => ['pagetest' => '2031-02-03']]);

            self::assertSame([], $refused);
            self::assertCount(1, $done);
            self::assertSame(self::KEY, self::key('pagetest'));
            self::assertSame(mktime(0, 0, 0, 2, 3, 2031), self::row('pagetest')['expires']);
            self::assertSame('key[pagetest][-]', KeyPage::inputName(new Service('pagetest', '', '', ['' => '']), ''));
        }

        /** the page shows empty inputs, so most of a posted form is empty */
        public function test_handle_emptyInputsChangeNothing(): void
        {
            self::post(['key' => ['pagetest' => ['-' => self::KEY]]]);
            TableDb::$log = [];

            self::assertSame([[], []], self::post(['key' => ['pagetest' => ['-' => ''], 'pagepair' => ['url' => '', 'token' => '']], 'expires' => ['pagetest' => '2031-02-03']]));

            self::assertSame([], TableDb::writes());
            self::assertSame(self::KEY, self::key('pagetest'));
        }

        public function test_handle_forget(): void
        {
            self::post(['key' => ['pagetest' => ['-' => self::KEY]]]);

            [$done, $refused] = self::post(['forget' => ['pagetest' => '1'], 'key' => ['pagetest' => ['-' => 'sk-example-ignored-0000000000']]]);

            self::assertSame([], $refused);
            self::assertCount(1, $done);
            self::assertNull(self::key('pagetest'));
            self::assertFalse(self::row('pagetest')['here']);
        }

        public function test_handle_vendorTheModuleDoesNotOffer_isIgnored(): void
        {
            self::assertSame([[], []], self::post(['key' => ['openai' => ['-' => self::KEY]], 'forget' => ['openai' => '1']]));

            self::assertSame([], TableDb::writes());
        }

        public function test_handle_contextTheServiceDoesNotOffer_isIgnored(): void
        {
            self::post(['key' => ['pagetest' => ['-' => self::KEY, 'login' => 'example-login-0001']]]);

            self::assertSame(self::KEY, self::key('pagetest'));
            self::assertSame(self::KEY, self::key('pagetest', 'login'), 'no login stored - the key of the service answers');
            self::assertSame([''], array_keys(Record::find(self::MODULE, '', 'PAGETEST')?->keys() ?? []));
        }

        /** an old token must not go to a new address another manager entered */
        public function test_handle_aServiceWithMoreKeys_takesThemAllTogether(): void
        {
            [$done, $refused] = self::post(['key' => ['pagepair' => ['url' => 'https://b.example.org/']]]);

            self::assertSame([], $done);
            self::assertStringContainsString('Example stats', $refused[0] ?? '');
            self::assertSame([], TableDb::writes());

            self::post(['key' => ['pagepair' => ['url' => 'https://b.example.org/', 'token' => 'token-0123456789abcdef']]]);
            self::assertSame('token-0123456789abcdef', self::key('pagepair', 'token'));
        }

        public function test_handle_withoutPermission_storesNothing(): void
        {
            $GLOBALS['permission_to']['slice'][self::MODULE] = 'C';   // the fields, not the settings

            [$done, $refused] = self::post(['key' => ['pagetest' => ['-' => self::KEY]]]);

            self::assertSame([], $done);
            self::assertStringContainsString('may not', $refused[0] ?? '');
            self::assertSame([], TableDb::writes());
        }

        public function test_handle_badDate_isRefused(): void
        {
            foreach (['2031-02-30', '3. 2. 2031', '2031-02-03 10:00', ['2031-02-03']] as $date) {
                [$done, $refused] = self::post(['key' => ['pagetest' => ['-' => self::KEY]], 'expires' => ['pagetest' => $date]]);

                self::assertSame([], $done);
                self::assertStringContainsString('YYYY-MM-DD', $refused[0] ?? '');
            }
            self::assertSame([], TableDb::writes());
        }

        public function test_rows_showAHintNeverTheKey(): void
        {
            self::post(['key' => ['pagetest' => ['-' => self::KEY]]]);

            $row = self::row('pagetest');

            self::assertTrue($row['here']);
            self::assertSame(['' => '…6789'], $row['hints']);
            self::assertStringContainsString('…6789', $row['text']);
            self::assertStringContainsString('user 42', $row['text']);
            $shown = serialize(array_map(static fn(array $r): array => array_diff_key($r, ['service' => 1]), self::page()->rows()));
            self::assertStringNotContainsString(self::KEY, $shown);
            self::assertStringNotContainsString(Seal::PREFIX, $shown, 'nor the sealed text');
        }

        /** the end of a key is still a part of it */
        public function test_rows_withoutPermission_showNoHint(): void
        {
            self::post(['key' => ['pagetest' => ['-' => self::KEY]]]);
            $GLOBALS['permission_to']['slice'][self::MODULE] = 'C';

            $row = self::row('pagetest');

            self::assertTrue($row['here']);
            self::assertSame([], $row['hints']);
            self::assertStringNotContainsString('6789', $row['text']);
        }

        public function test_rows_keyOfTheWebsiteInUse(): void
        {
            $record = Record::make(self::SITE, '', 'PAGETEST');
            $record->setKeys(['' => 'site-key-0123456789'], self::UID, 1_700_000_000, 0);
            $record->save();

            $row = self::row('pagetest');

            self::assertFalse($row['here']);
            self::assertStringContainsString('website First web is used', $row['text']);
            self::assertStringNotContainsString('6789', $row['text']);
        }

        /** a module of more websites: the page names the one whose key is used */
        public function test_rows_moreWebsites_nameTheOneThatAnswers(): void
        {
            $record = Record::make(self::SITE_2, '', 'PAGETEST');
            $record->setKeys(['' => 'site-key-0123456789'], self::UID, 1_700_000_000, 0);
            $record->save();

            $row = self::row('pagetest', [self::SITE, self::SITE_2]);

            self::assertFalse($row['here']);
            self::assertStringContainsString('website Second web is used', $row['text']);
            self::assertStringNotContainsString('First web', $row['text']);
        }

        /** the first website's key does not open: the service fails, also when the second has a good one */
        public function test_rows_moreWebsites_keyOfTheFirstThatDoesNotOpen(): void
        {
            foreach ([self::SITE, self::SITE_2] as $site) {
                $record = Record::make($site, '', 'PAGETEST');
                $record->setKeys(['' => 'site-key-0123456789'], self::UID, 1_700_000_000, 0);
                $record->save();
            }
            $id = Record::idFor(self::SITE, '', 'PAGETEST');
            foreach (TableDb::$tables['object_text'] as $i => $row) {
                if (($row['object_id'] === $id) && ($row['property'] === 'sealed')) {
                    TableDb::$tables['object_text'][$i]['value'] = Seal::PREFIX . 'c29tZXRoaW5nIGVsc2U';
                }
            }

            $row = self::row('pagetest', [self::SITE, self::SITE_2]);

            self::assertStringContainsString('fails', $row['text']);
            self::assertStringContainsString('First web', $row['text']);
            self::assertStringNotContainsString('Second web', $row['text']);
        }

        /** the dictation fails on it - the page must not say the website pays */
        public function test_rows_keyOfTheWebsiteThatDoesNotOpen(): void
        {
            $record = Record::make(self::SITE, '', 'PAGETEST');
            $record->setKeys(['' => 'site-key-0123456789'], self::UID, 1_700_000_000, 0);
            $record->save();
            $id = Record::idFor(self::SITE, '', 'PAGETEST');
            foreach (TableDb::$tables['object_text'] as $i => $row) {
                if (($row['object_id'] === $id) && ($row['property'] === 'sealed')) {
                    TableDb::$tables['object_text'][$i]['value'] = Seal::PREFIX . 'c29tZXRoaW5nIGVsc2U';
                }
            }

            $row = self::row('pagetest');

            self::assertFalse($row['here']);
            self::assertStringContainsString('fails', $row['text']);
            self::assertStringContainsString('First web', $row['text']);
        }

        public function test_rows_keyOfTheServerInUse(): void
        {
            define('AA_APIKEY_PAGETEST', 'server-key-0123456789');
            define('AA_APIKEY_PAGEPAIR_TOKEN', 'server-token-0123456789');

            self::assertStringContainsString('server', self::row('pagetest')['text']);
            self::assertStringContainsString('server', self::row('pagepair')['text'], 'a service of more keys has no constant of the vendor alone');
        }

        public function test_rows_noKeyAnywhere(): void
        {
            self::assertSame('Not set', self::row('pagetest')['text']);
        }

        public function test_rows_damagedKey(): void
        {
            self::post(['key' => ['pagetest' => ['-' => self::KEY]]]);
            $id = Record::idFor(self::MODULE, '', 'PAGETEST');
            foreach (TableDb::$tables['object_text'] as $i => $row) {
                if (($row['object_id'] === $id) && ($row['property'] === 'sealed')) {
                    TableDb::$tables['object_text'][$i]['value'] = Seal::PREFIX . 'c29tZXRoaW5nIGVsc2U';
                }
            }

            $row = self::row('pagetest');

            self::assertTrue($row['damaged']);
            self::assertStringContainsString('again', $row['text']);
        }
    }
}
