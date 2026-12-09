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
    use Tests\Unit\Credential\Fixtures\RecordDb;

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
        private const SITE_2 = 'fedcba9876543210fedcba9876543210';
        private const FIELD  = 'text...........1';
        private const MOVED  = '99999999999999999999999999999999';   // the id the module got
        private const VENDOR = 'SCOPETEST';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
            require_once __DIR__ . '/fixtures/RecordDb.php';
        }

        protected function setUp(): void
        {
            TableDb::reset();
            TableDb::$answer     = RecordDb::answer(...);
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
            return Scope::ofModule(self::MODULE, static fn(): array => [self::SITE])->withField(self::FIELD);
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

        /** a module of two websites, SITE the older one */
        private static function twoSites(): Scope
        {
            return Scope::ofModule(self::MODULE, static fn(): array => [self::SITE, self::SITE_2]);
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
            self::assertSame('module-key-0001', Store::resolveFor(Scope::ofModule(self::MODULE, static fn(): array => [self::SITE]), 'scopetest')?->reveal(), 'a scope without the field');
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

        /** as AA\Optimize\ChangeModuleId leaves it: the rows of the module's records get its new id as their
         *  owner, the records keep their ids */
        private static function changeModuleId(string $from, string $to): void
        {
            foreach (TableDb::$tables['object_text'] as $i => $row) {
                if ($row['value'] === $from) {
                    TableDb::$tables['object_text'][$i]['value'] = $to;
                }
            }
        }

        public function test_moduleWithAnotherId_throws_notTheServerKey(): void
        {
            self::record(self::MODULE, '', ['' => 'module-key-0001']);
            self::changeModuleId(self::MODULE, self::MOVED);
            $scope = Scope::ofModule(self::MOVED, static fn(): array => [self::SITE])->withField(self::FIELD);

            self::assertSame(Level::Module, Store::levelFor($scope, 'scopetest'), 'it answers - and fails');
            $state = Store::stateFor($scope, Level::Module, 'scopetest');
            self::assertTrue($state['here']);
            self::assertTrue($state['damaged']);
            try {
                Store::resolveFor($scope, 'scopetest');
                self::fail('the server key must not take the place of the module\'s own');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString(self::MOVED, $e->getMessage());
                self::assertStringNotContainsString('key-0001', $e->getMessage());
            }
        }

        public function test_moduleWithAnotherId_throws_notTheWebsiteKey(): void
        {
            self::record(self::SITE, '', ['' => 'site-key-0001']);
            self::record(self::MODULE, '', ['' => 'module-key-0001']);
            self::changeModuleId(self::MODULE, self::MOVED);

            $this->expectException(\UnexpectedValueException::class);
            Store::resolveFor(Scope::ofModule(self::MOVED, static fn(): array => [self::SITE]), 'scopetest');
        }

        /** keys entered again after the change of the id answer, the old record is no hindrance */
        public function test_moduleWithAnotherId_keysEnteredAgain_answer(): void
        {
            self::record(self::MODULE, '', ['' => 'module-key-0001']);
            self::changeModuleId(self::MODULE, self::MOVED);
            self::record(self::MOVED, '', ['' => 'module-key-0002']);

            self::assertSame('module-key-0002', Store::resolveFor(Scope::ofModule(self::MOVED, static fn(): array => [self::SITE]), 'scopetest')?->reveal());
        }

        public function test_moreWebsites_theFirstThatHasTheServiceAnswers(): void
        {
            self::assertSame('server-key-of-scopetest-0001', Store::resolveFor(self::twoSites(), 'scopetest')?->reveal());
            self::assertSame([Level::Install, '', false], Store::answerFor(self::twoSites(), 'scopetest'));

            self::record(self::SITE_2, '', ['' => 'site2-key-0001']);
            self::assertSame('site2-key-0001', Store::resolveFor(self::twoSites(), 'scopetest')?->reveal());
            self::assertSame([Level::Site, self::SITE_2, false], Store::answerFor(self::twoSites(), 'scopetest'));

            self::record(self::SITE, '', ['' => 'site1-key-0001']);
            self::assertSame('site1-key-0001', Store::resolveFor(self::twoSites(), 'scopetest')?->reveal());
            self::assertSame([Level::Site, self::SITE, false], Store::answerFor(self::twoSites(), 'scopetest'));
            self::assertSame(Level::Site, Store::levelFor(self::twoSites(), 'scopetest'));

            self::record(self::MODULE, '', ['' => 'module-key-0001']);
            self::assertSame([Level::Module, self::MODULE, false], Store::answerFor(self::twoSites(), 'scopetest'));
        }

        /** a record of an earlier website that does not open stops the service - the next website's key
         *  must not quietly pay instead */
        public function test_moreWebsites_damagedRecordOfTheFirst_throws_notTheKeyOfTheSecond(): void
        {
            self::record(self::SITE, '', ['' => 'site1-key-0001']);
            self::record(self::SITE_2, '', ['' => 'site2-key-0001']);
            self::damage(self::SITE, '');

            self::assertSame([Level::Site, self::SITE, true], Store::answerFor(self::twoSites(), 'scopetest'));
            try {
                Store::resolveFor(self::twoSites(), 'scopetest');
                self::fail('the key of the second website must not take the place of the first one\'s');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString(self::SITE, $e->getMessage());
                self::assertStringNotContainsString(self::SITE_2, $e->getMessage());
                self::assertStringNotContainsString('key-0001', $e->getMessage());
            }
        }

        /** the first website got another id: its record lies where no lookup finds it, and it still stops the service */
        public function test_moreWebsites_firstWebsiteWithAnotherId_throws_namingIt(): void
        {
            self::record(self::SITE, '', ['' => 'site1-key-0001']);
            self::record(self::SITE_2, '', ['' => 'site2-key-0001']);
            self::changeModuleId(self::SITE, self::MOVED);
            $scope = Scope::ofModule(self::MODULE, static fn(): array => [self::SITE_2, self::MOVED, self::SITE]);

            self::assertSame('site2-key-0001', Store::resolveFor(Scope::ofModule(self::MODULE, static fn(): array => [self::SITE_2]), 'scopetest')?->reveal());
            $moved_first = Scope::ofModule(self::MODULE, static fn(): array => [self::MOVED, self::SITE_2]);
            self::assertSame([Level::Site, self::MOVED, true], Store::answerFor($moved_first, 'scopetest'));
            try {
                Store::resolveFor($moved_first, 'scopetest');
                self::fail('the key of the second website must not take the place of the first one\'s');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString(self::MOVED, $e->getMessage());
                self::assertStringNotContainsString(self::SITE_2, $e->getMessage());
            }
            self::assertSame('site2-key-0001', Store::resolveFor($scope, 'scopetest')?->reveal(), 'a website after the one that answers is not asked');
        }

        /** with more websites it is not said which one's keys the level means */
        public function test_moreWebsites_siteLevelTellsNothingAndTakesNoWrite(): void
        {
            self::record(self::SITE, '', ['' => 'site1-key-abcdefgh-1111']);

            $state = Store::stateFor(self::twoSites(), Level::Site, 'scopetest');
            self::assertFalse($state['here']);
            self::assertSame([], $state['hints']);
            self::assertSame(Level::Site, $state['answers']);
            self::assertFalse(Store::mayManage(self::twoSites(), Level::Site, 'uid-1', static fn(): bool => true));
            self::assertNotNull(Store::forget(self::twoSites(), Level::Site, 'scopetest', 'uid-1'));
            self::assertSame('site1-key-abcdefgh-1111', Store::resolveFor(self::twoSites(), 'scopetest')?->reveal());
        }

        public function test_answerFor_noneAndUnnamedService(): void
        {
            self::assertNull(Store::answerFor(self::scope(), 'scopenosuch'));
            self::assertNull(Store::answerFor(self::scope(), ' _ '));
            self::record(self::MODULE, '', ['' => 'module-key-0001']);
            self::damage(self::MODULE, '');
            self::assertSame([Level::Module, self::MODULE, true], Store::answerFor(self::scope(), 'scopetest'));
        }

        public function test_recordOfAnotherField_isNotOfThisOne(): void
        {
            self::record(self::MODULE, 'text...........2', ['' => 'field2-key-0001']);

            self::assertSame('server-key-of-scopetest-0001', self::key());
            self::assertSame(Level::Install, Store::levelFor(self::scope(), 'scopetest'));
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
