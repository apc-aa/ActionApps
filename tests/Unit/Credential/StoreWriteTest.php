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

    use AA\Credential\Level;
    use AA\Credential\Record;
    use AA\Credential\Scope;
    use AA\Credential\Store;
    use AA\Util\Seal;
    use AA_Perm;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;
    use Tests\Unit\Credential\Fixtures\RecordDb;

    /**
     * Keys set and removed through Store, which checks the right itself: a page that forgot to ask, or a
     * request naming another module or level, changes nothing. AA_SECRET and the AA_APIKEY_* keys are
     * constants, so each test runs in its own process.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class StoreWriteTest extends TestCase
    {
        private const UID    = '42';
        private const MODULE = '1234567890abcdef1234567890abcdef';
        private const SITE   = 'abcdef0123456789abcdef0123456789';
        private const SLICE  = 'fedcba9876543210fedcba9876543210';   // a slice, not a Site module
        private const FIELD  = 'text...........1';
        private const KEY    = 'sk-example-written-key-0123456789';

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
                ? [['unpackid' => self::MODULE, 'type' => 'S'], ['unpackid' => self::SITE, 'type' => 'W'], ['unpackid' => self::SLICE, 'type' => 'S']]
                : RecordDb::answer($sql);
            TableDb::$tables['module'] = [
                ['id' => self::MODULE, 'type' => 'S', 'deleted' => 0],
                ['id' => self::SITE, 'type' => 'W', 'deleted' => 0],
                ['id' => self::SLICE, 'type' => 'S', 'deleted' => 0],
            ];
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb()];
            if (!str_contains($this->name(), 'withoutServerSecret')) {
                define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');
            }
            define('AA_APIKEY_WRITETEST', 'server-key-of-writetest-0001');

            class_exists(AA_Perm::class);   // CheckPerms() and the PS_* letters
            self::logIn(self::UID);
        }

        /** what AA_Auth and AA_Perm::cache() leave for the logged-in user; CheckPerms() and IsSuperadmin() read it */
        private static function logIn(string $uid, bool $superadmin = false): void
        {
            $GLOBALS['auth']           = new class ($uid) {
                public function __construct(private readonly string $uid) {}

                public function getUid(): string
                {
                    return $this->uid;
                }
            };
            $GLOBALS['permission_uid'] = $uid;
            $GLOBALS['permission_to']  = ['aa' => [AA_ID => $superadmin ? AA_Perm::ROLES['SUPER']['perm'] : ''], 'slice' => $superadmin ? [] : [self::MODULE => 'AC', self::SITE => 'A', self::SLICE => 'A']];
            $GLOBALS['r_superuser']    = $superadmin ? [AA_ID => true] : [];
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            TableDb::reset();
            unset($GLOBALS['auth'], $GLOBALS['permission_uid'], $GLOBALS['permission_to'], $GLOBALS['r_superuser']);
        }

        private static function scope(string $site = self::SITE): Scope
        {
            return Scope::ofModule(self::MODULE, static fn(): array => [$site])->withField(self::FIELD);
        }

        /** @param array<string, string> $keys */
        private static function put(array $keys, Level $level = Level::Module, string $vendor = 'writetest', string $uid = self::UID): ?string
        {
            return Store::put(self::scope(), $level, $vendor, $keys, $uid);
        }

        private static function key(string $context = ''): ?string
        {
            return Store::resolveFor(self::scope(), 'writetest', $context)?->reveal();
        }

        /** @return list<array<string, mixed>> */
        private static function logged(string $type): array
        {
            return array_values(array_filter(TableDb::rows('log'), static fn(array $r): bool => $r['type'] === $type));
        }

        /** @param string $says a part of the refusal - which check stopped it */
        private function assertNothingWritten(?string $refusal, string $says): void
        {
            self::assertStringContainsString($says, (string) $refusal);
            self::assertSame([], TableDb::writes());
        }

        public function test_put_withoutPermission_storesNothing(): void
        {
            $GLOBALS['permission_to']['slice'][self::MODULE] = 'C';   // the fields, not the settings

            $this->assertNothingWritten(self::put(['' => self::KEY]), 'may not');
        }

        public function test_put_levelTheScopeLacks_isRefused(): void
        {
            $this->assertNothingWritten(Store::put(Scope::ofModule(self::MODULE, static fn(): array => []), Level::Site, 'writetest', ['' => self::KEY], self::UID), 'level');
            $this->assertNothingWritten(Store::put(Scope::ofModule(self::MODULE, static fn(): array => [self::SITE]), Level::Field, 'writetest', ['' => self::KEY], self::UID), 'level');
        }

        public function test_put_installLevel_isRefused(): void
        {
            $GLOBALS['permission_to']['aa'][AA_ID] = AA_Perm::ROLES['SUPER']['perm'];

            $this->assertNothingWritten(self::put(['' => self::KEY], Level::Install), 'config.php');
        }

        /** "save a key and try it" in one request */
        public function test_put_thenResolveFor_givesTheKey(): void
        {
            self::assertSame('server-key-of-writetest-0001', self::key());

            self::assertNull(self::put(['' => self::KEY]));
            self::assertSame(self::KEY, self::key());

            self::assertNull(self::put(['' => 'sk-example-another-key-9876543210']));
            self::assertSame('sk-example-another-key-9876543210', self::key());
        }

        public function test_put_secondContext_keepsTheFirst(): void
        {
            self::assertNull(self::put(['login' => 'example-login-0001']));
            self::assertNull(self::put(['password' => 'example-password-0001', 'login' => '']));

            self::assertSame('example-login-0001', self::key('login'));
            self::assertSame('example-password-0001', self::key('password'));
        }

        /** A service whose address and token are two keys: another manager who enters only a new address
         *  must enter the token too - else the token somebody else entered would go to that address. */
        public function test_put_byAnotherManager_dropsTheKeysTheyLeftOut(): void
        {
            self::assertNull(self::put(['url' => 'https://a.example.org/', 'token' => 'token-of-the-first-0001']));
            self::logIn('43');

            self::assertNull(self::put(['url' => 'https://b.example.org/'], uid: '43'));

            self::assertSame('https://b.example.org/', self::key('url'));
            self::assertNull(self::key('token'));
        }

        public function test_put_byTheSameManager_keepsTheKeysTheyLeftOut(): void
        {
            self::assertNull(self::put(['url' => 'https://a.example.org/', 'token' => 'token-of-the-first-0001']));

            self::assertNull(self::put(['url' => 'https://b.example.org/']));

            self::assertSame('https://b.example.org/', self::key('url'));
            self::assertSame('token-of-the-first-0001', self::key('token'));
        }

        public function test_put_bySuperadmin_keepsTheKeysTheyLeftOut(): void
        {
            self::assertNull(self::put(['url' => 'https://a.example.org/', 'token' => 'token-of-the-first-0001']));
            self::logIn('44', true);

            self::assertNull(self::put(['url' => 'https://b.example.org/'], uid: '44'));

            self::assertSame('token-of-the-first-0001', self::key('token'));
        }

        public function test_put_fieldAndSite_needTheirOwnRights(): void
        {
            self::assertNull(self::put(['' => 'field-key-0001'], Level::Field));
            self::assertNull(self::put(['' => 'site-key-0001'], Level::Site));
            self::assertSame('field-key-0001', self::key());

            $GLOBALS['permission_to']['slice'][self::MODULE] = 'A';   // no longer the fields
            self::assertStringContainsString('may not', (string) self::put(['' => 'field-key-0002'], Level::Field));
        }

        public function test_put_multiLineJson_isStoredOnOneLine(): void
        {
            $json = "{\n  \"type\": \"service_account\",\n  \"private_key\": \"-----BEGIN PRIVATE KEY-----\\nMIIE\\n-----END PRIVATE KEY-----\\n\",\n  \"client_id\": \"123\"\n}\n";

            self::assertNull(self::put(['service_account' => $json]));

            $stored = self::key('service_account');
            self::assertSame('{"type":"service_account","private_key":"-----BEGIN PRIVATE KEY-----\nMIIE\n-----END PRIVATE KEY-----\n","client_id":"123"}', $stored);
            self::assertSame(json_decode($json, true), json_decode((string) $stored, true));
        }

        public function test_put_lineBreakInPlainText_isRefused(): void
        {
            $this->assertNothingWritten(self::put(['' => self::KEY . "\n"]), 'one line');
            $this->assertNothingWritten(self::put(['' => "first\r\nX-Injected: 1"]), 'one line');
            $this->assertNothingWritten(self::put(['' => "key\0rest"]), 'one line');
            $this->assertNothingWritten(self::put(['' => "\"a json string\"\n"]), 'one line');
            $this->assertNothingWritten(self::put(['' => "\xC3\x28"]), 'one line');
        }

        public function test_put_nothingOrTooMuch_isRefused(): void
        {
            $this->assertNothingWritten(self::put(['' => '', 'login' => '']), 'No key');
            $this->assertNothingWritten(self::put(['' => str_repeat('k', 16385)]), 'at most');
            $this->assertNothingWritten(self::put(['' => self::KEY], vendor: ' _ '), 'service');
        }

        public function test_put_withoutServerSecret_isRefused(): void
        {
            $this->assertNothingWritten(self::put(['' => self::KEY]), 'AA_SECRET');
        }

        /** as after another AA_SECRET - the keys given now replace it, the old ones are lost */
        public function test_put_overADamagedRecord_replacesIt(): void
        {
            self::assertNull(self::put(['' => self::KEY]));
            $id = Record::idFor(self::MODULE, '', 'WRITETEST');
            foreach (TableDb::$tables['object_text'] as $i => $row) {
                if (($row['object_id'] === $id) && ($row['property'] === 'sealed')) {
                    TableDb::$tables['object_text'][$i]['value'] = Seal::PREFIX . 'c29tZXRoaW5nIGVsc2U';
                }
            }

            self::assertNull(self::put(['login' => 'example-login-0002']));

            self::assertSame('example-login-0002', self::key('login'));
            self::assertNull(self::key(), 'neither the lost key nor the server one');
        }

        public function test_put_isLoggedWithoutTheValue(): void
        {
            self::put(['' => self::KEY, 'login' => 'example-login-0003']);

            $logged = self::logged(Store::EVENT_SET);
            self::assertCount(1, $logged);
            self::assertSame(self::MODULE, $logged[0]['selector']);
            self::assertSame('WRITETEST::module:,LOGIN:42', $logged[0]['params']);
            self::assertSame(self::UID, $logged[0]['user']);
            $all = serialize(TableDb::$tables) . implode("\n", TableDb::$log);
            self::assertStringNotContainsString(self::KEY, $all);
            self::assertStringNotContainsString('example-login-0003', $all);
        }

        public function test_forget_removesTheRecord_andIsLogged(): void
        {
            self::put(['' => self::KEY]);

            self::assertNull(Store::forget(self::scope(), Level::Module, 'writetest', self::UID));

            self::assertSame('server-key-of-writetest-0001', self::key());
            self::assertSame([], array_filter(TableDb::rows('object_text'), static fn(array $r): bool => $r['object_id'] === Record::idFor(self::MODULE, '', 'WRITETEST')));
            self::assertSame('WRITETEST::module:42', self::logged(Store::EVENT_DEL)[0]['params'] ?? null);
            self::assertNotNull(Store::forget(self::scope(), Level::Module, 'writetest', self::UID), 'nothing left to remove');
        }

        /** after AA\Optimize\ChangeModuleId the keys lie under the module's former id: a page shows them set here
         *  but damaged, and Remove takes them away - the service of the module fails until then */
        public function test_forget_removesTheKeysLeftUnderAFormerIdOfTheModule(): void
        {
            $former = '99999999999999999999999999999999';
            foreach (['', self::FIELD] as $field) {
                $record = Record::make($former, $field, 'WRITETEST');
                $record->setKeys(['' => self::KEY], self::UID, 1_700_000_000, 0);
                $record->save();
            }
            foreach (TableDb::$tables['object_text'] as $i => $row) {      // as AA\Optimize\ChangeModuleId leaves it
                if ($row['value'] === $former) {
                    TableDb::$tables['object_text'][$i]['value'] = self::MODULE;
                }
            }
            $page = Scope::ofModule(self::MODULE, static fn(): array => [self::SITE]);   // as the page of the module: no field
            self::assertTrue(Store::stateFor($page, Level::Module, 'writetest')['damaged']);

            self::assertNull(Store::forget($page, Level::Module, 'writetest', self::UID));

            $left = array_unique(array_column(TableDb::rows('object_text'), 'object_id'));
            self::assertSame([Record::idFor($former, self::FIELD, 'WRITETEST')], array_values($left), 'the record of the field stays');
            self::assertFalse(Store::stateFor($page, Level::Module, 'writetest')['here']);
            self::assertSame('WRITETEST::module:42', self::logged(Store::EVENT_DEL)[0]['params'] ?? null);
        }

        public function test_forget_withoutPermission_keepsIt(): void
        {
            self::put(['' => self::KEY]);
            $GLOBALS['permission_to']['slice'][self::MODULE] = '';
            TableDb::$log = [];

            self::assertStringContainsString('may not', (string) Store::forget(self::scope(), Level::Module, 'writetest', self::UID));

            self::assertSame([], TableDb::writes());
            self::assertSame(self::KEY, self::key());
        }

        /** the right A in a slice is no right to the keys of a website */
        public function test_siteLevel_needsARealSiteModule(): void
        {
            $this->assertNothingWritten(Store::put(self::scope(self::SLICE), Level::Site, 'writetest', ['' => self::KEY], self::UID), 'may not');

            self::assertNull(self::put(['' => self::KEY], Level::Site));
        }

        public function test_mayManage_asksTheLetterOfTheLevelOnItsModule(): void
        {
            $asked = [];
            $perm  = static function (string $module_id, string $letter) use (&$asked): bool {
                $asked[] = "$module_id:$letter";
                return true;
            };

            self::assertTrue(Store::mayManage(self::scope(), Level::Field, self::UID, $perm));
            self::assertTrue(Store::mayManage(self::scope(), Level::Module, self::UID, $perm));
            self::assertTrue(Store::mayManage(self::scope(), Level::Site, self::UID, $perm));
            self::assertFalse(Store::mayManage(self::scope(), Level::Install, self::UID, $perm));
            self::assertFalse(Store::mayManage(self::scope(), Level::Module, '', $perm));
            self::assertSame([self::MODULE . ':C', self::MODULE . ':A', self::SITE . ':A'], $asked);
        }
    }
}
