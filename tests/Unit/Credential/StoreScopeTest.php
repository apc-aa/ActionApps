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
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;

    /**
     * Which level answers for a service - the field, the module, the website, config.php - and that the
     * keys of one service never mix levels. The records are written here as Store::put() leaves them;
     * who may write them is StoreWriteTest's. AA_SECRET and the AA_APIKEY_* keys are constants, so each
     * test runs in its own process.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class StoreScopeTest extends TestCase
    {
        private const MODULE = '1234567890abcdef1234567890abcdef';
        private const SITE   = 'abcdef0123456789abcdef0123456789';
        private const FIELD  = 'text...........1';
        private const VENDOR = 'SCOPETEST';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
        }

        protected function setUp(): void
        {
            TableDb::reset();
            TableDb::$answer     = TableDb::objectLoad(...);
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb()];
            if (!str_contains($this->name(), 'withoutServerSecret')) {
                define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');
            }
            define('AA_APIKEY_SCOPETEST', 'server-key-of-scopetest-0001');
            define('AA_APIKEY_SCOPETEST_PASSWORD', 'server-password-of-scopetest-0002');
            define('AA_APIKEY_SCOPEPAIR_PASSWORD', 'server-password-of-scopepair-0003');
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            TableDb::reset();
        }

        private static function scope(): Scope
        {
            return Scope::ofModuleInSite(self::MODULE, self::SITE)->withField(self::FIELD);
        }

        /** @param array<string, string> $keys */
        private static function record(string $owner, string $field, array $keys): void
        {
            $record = Record::make($owner, $field, self::VENDOR);
            $record->setKeys($keys, 'uid-1', 1_700_000_000, 0);
            $record->save();
        }

        /** as after another AA_SECRET: the record is there, its seal does not open */
        private static function damage(string $owner, string $field): void
        {
            $id = Record::idFor($owner, $field, self::VENDOR);
            foreach (TableDb::$tables['object_text'] as $i => $row) {
                if (($row['object_id'] === $id) && ($row['property'] === 'sealed')) {
                    TableDb::$tables['object_text'][$i]['value'] = Seal::PREFIX . 'c29tZXRoaW5nIGVsc2U';
                }
            }
        }

        private static function key(string $context = ''): ?string
        {
            return Store::resolveFor(self::scope(), 'scopetest', $context)?->reveal();
        }

        public function test_fieldBeatsModuleBeatsSiteBeatsConfig(): void
        {
            self::assertSame('server-key-of-scopetest-0001', self::key());

            self::record(self::SITE, '', ['' => 'site-key-0001']);
            self::assertSame('site-key-0001', self::key());

            self::record(self::MODULE, '', ['' => 'module-key-0001']);
            self::assertSame('module-key-0001', self::key());

            self::record(self::MODULE, self::FIELD, ['' => 'field-key-0001']);
            self::assertSame('field-key-0001', self::key());
            self::assertSame('module-key-0001', Store::resolveFor(Scope::ofModuleInSite(self::MODULE, self::SITE), 'scopetest')?->reveal(), 'a scope without the field');
        }

        /** a level that has one service has no say in another */
        public function test_otherVendor_isNotAnsweredByTheRecord(): void
        {
            self::record(self::MODULE, '', ['' => 'module-key-0001']);

            self::assertSame('server-password-of-scopepair-0003', Store::resolveFor(self::scope(), 'scopepair', 'password')?->reveal());
        }

        public function test_noRecord_fallsToConfig(): void
        {
            self::assertSame('server-password-of-scopetest-0002', self::key('password'));
            self::assertSame('server-key-of-scopetest-0001', self::key('login'), 'as resolve(): the key of the vendor');
            self::assertNull(Store::resolveFor(self::scope(), 'scopenosuch'));
        }

        public function test_contextMissingInTheRecord_usesItsVendorKey(): void
        {
            self::record(self::MODULE, '', ['' => 'module-key-0001']);

            self::assertSame('module-key-0001', self::key('login'));
        }

        /** a module that set only its login must not have the server's password sent with it */
        public function test_recordWithOnlyLogin_passwordIsNull_notTheServers(): void
        {
            self::record(self::MODULE, '', ['LOGIN' => 'module-login-0001']);

            self::assertSame('module-login-0001', self::key('login'));
            self::assertNull(self::key('password'));
            self::assertNull(self::key(), 'nor the server key of the vendor');
        }

        public function test_damagedRecord_throws_andNeverFallsHigher(): void
        {
            self::record(self::SITE, '', ['' => 'site-key-0001']);
            self::record(self::MODULE, '', ['' => 'module-key-0001']);
            self::damage(self::MODULE, '');

            try {
                self::key();
                self::fail('a damaged record must not let the website key in');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString(self::VENDOR, $e->getMessage());
                self::assertStringContainsString(self::MODULE, $e->getMessage());
                self::assertStringNotContainsString('key-0001', $e->getMessage());
                self::assertNull($e->getPrevious());
            }
        }

        /** AA_SECRET left out of config.php: the module's record does not open, and the server key
         *  must not take its place */
        public function test_withoutServerSecret_storedRecord_throws_notTheServerKey(): void
        {
            $id = Record::idFor(self::MODULE, '', self::VENDOR);
            foreach (['aa_type' => Record::class, 'aa_owner' => self::MODULE, 'vendor' => self::VENDOR, 'field' => '', 'sealed' => Seal::PREFIX . 'c29tZXRoaW5nIGVsc2U'] as $property => $value) {
                TableDb::$tables['object_text'][] = ['id' => 100000 + count(TableDb::$tables['object_text'] ?? []), 'object_id' => $id, 'property' => $property, 'priority' => 0, 'value' => $value, 'flag' => null];
            }

            $this->expectException(\UnexpectedValueException::class);
            self::key();
        }

        public function test_levelFor(): void
        {
            self::assertNull(Store::levelFor(self::scope(), 'scopenosuch'));
            self::assertSame(Level::Install, Store::levelFor(self::scope(), 'scopetest'));
            self::assertNull(Store::levelFor(self::scope(), 'scopepair'), 'only a constant of a context - not asked about');
            self::assertSame(Level::Install, Store::levelFor(self::scope(), 'scopepair', ['login', 'password']));

            self::record(self::SITE, '', ['' => 'site-key-0001']);
            self::assertSame(Level::Site, Store::levelFor(self::scope(), 'scopetest'));
            self::record(self::MODULE, '', ['' => 'module-key-0001']);
            self::assertSame(Level::Module, Store::levelFor(self::scope(), 'scopetest'));
            self::record(self::MODULE, self::FIELD, ['' => 'field-key-0001']);
            self::assertSame(Level::Field, Store::levelFor(self::scope(), 'scopetest'));
        }

        public function test_stateFor_givesHintsOnlyOfTheLevelAsked(): void
        {
            self::record(self::SITE, '', ['' => 'site-key-abcdefgh-1111']);
            self::record(self::MODULE, '', ['' => 'module-key-abcdefgh-2222', 'LOGIN' => 'short']);

            $module = Store::stateFor(self::scope(), Level::Module, 'scopetest');
            self::assertTrue($module['here']);
            self::assertFalse($module['damaged']);
            self::assertSame(['' => '…2222', 'LOGIN' => '***'], $module['hints']);
            self::assertSame('uid-1', $module['changed_by']);
            self::assertSame(1_700_000_000, $module['changed_at']);
            self::assertSame(Level::Module, $module['answers']);

            $site = Store::stateFor(self::scope(), Level::Site, 'scopetest');
            self::assertSame(['' => '…1111'], $site['hints']);
            self::assertSame(Level::Module, $site['answers'], 'the website has a key, the module answers');

            $field = Store::stateFor(self::scope(), Level::Field, 'scopetest');
            self::assertFalse($field['here']);
            self::assertSame([], $field['hints']);

            $install = Store::stateFor(self::scope(), Level::Install, 'scopetest');
            self::assertFalse($install['here']);
            self::assertSame([], $install['hints'], 'nothing of config.php');

            self::assertStringNotContainsString('abcdefgh', json_encode([$module, $site, $field, $install]));
        }

        public function test_stateFor_damaged(): void
        {
            self::record(self::MODULE, '', ['' => 'module-key-abcdefgh-2222']);
            self::damage(self::MODULE, '');

            $state = Store::stateFor(self::scope(), Level::Module, 'scopetest');
            self::assertTrue($state['here']);
            self::assertTrue($state['damaged']);
            self::assertSame([], $state['hints']);
            self::assertSame(Level::Module, $state['answers']);
        }
    }
}
