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

    use AA\Credential\Record;
    use AA\Util\Seal;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;

    /**
     * The keys of one service at one place, sealed in the object store. AA_SECRET is a constant, so each
     * test runs in its own process.
     */
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class RecordTest extends TestCase
    {
        private const OWNER = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
        private const OTHER = 'b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1';
        private const FIELD = 'text...........1';
        private const KEY   = 'sk-example-record-key-0123456789';
        private const LOGIN = 'example-login-42';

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
            define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            TableDb::reset();
        }

        private static function saved(string $owner = self::OWNER, string $field = '', string $vendor = 'OPENAI'): Record
        {
            $record = Record::make($owner, $field, $vendor);
            $record->setKeys(['' => self::KEY, 'LOGIN' => self::LOGIN], 'uid-1', 1_700_000_000, 0);
            $record->save();
            return $record;
        }

        public function test_idFor_isStableAndDiffersByOwnerFieldVendor(): void
        {
            $id = Record::idFor(self::OWNER, '', 'OPENAI');

            self::assertTrue(is_long_id($id));
            self::assertSame($id, Record::idFor(strtoupper(self::OWNER), '', 'OPENAI'), 'the owner in any letter case');
            self::assertNotSame($id, Record::idFor(self::OTHER, '', 'OPENAI'));
            self::assertNotSame($id, Record::idFor(self::OWNER, self::FIELD, 'OPENAI'));
            self::assertNotSame($id, Record::idFor(self::OWNER, '', 'GOOGLE'));
        }

        public function test_keys_roundTrip(): void
        {
            self::saved();

            $found = Record::find(self::OWNER, '', 'OPENAI');
            self::assertNotNull($found);
            self::assertSame(['', 'LOGIN'], array_keys($found->keys()));
            self::assertSame(self::KEY, $found->keys()['']->reveal());
            self::assertSame(self::LOGIN, $found->keys()['LOGIN']->reveal());
            self::assertSame('uid-1', $found->changedBy());
            self::assertSame(1_700_000_000, $found->changedAt());
            self::assertSame(0, $found->expires());
            self::assertTrue($found->opens());
        }

        public function test_find_none_isNull(): void
        {
            self::assertNull(Record::find(self::OWNER, '', 'OPENAI'));
        }

        /** rows of another service copied to the id of this one - not the keys asked for */
        public function test_find_recordOfAnotherVendorAtTheId_isRefused(): void
        {
            self::saved(vendor: 'GOOGLE');
            $from = Record::idFor(self::OWNER, '', 'GOOGLE');
            $to   = Record::idFor(self::OWNER, '', 'OPENAI');
            foreach (TableDb::$tables as $table => $rows) {
                foreach ($rows as $row) {
                    if (($row['object_id'] ?? null) === $from) {
                        TableDb::$tables[$table][] = ['id' => 900000 + count(TableDb::$tables[$table]), 'object_id' => $to] + $row;
                    }
                }
            }

            $this->expectException(\UnexpectedValueException::class);
            Record::find(self::OWNER, '', 'OPENAI');
        }

        public function test_formRefusal_always(): void
        {
            self::assertNotNull(Record::make(self::OWNER, '', 'OPENAI')->formRefusal());
            self::assertNotNull(self::saved()->formRefusal());
        }

        public function test_storedRows_holdNoClearKey(): void
        {
            self::saved();

            $all = serialize(TableDb::$tables) . implode("\n", TableDb::$log);
            self::assertStringNotContainsString(self::KEY, $all);
            self::assertStringNotContainsString(self::LOGIN, $all);
            $sealed = array_values(array_filter(TableDb::rows('object_text'), static fn(array $r): bool => $r['property'] === 'sealed'));
            self::assertCount(1, $sealed);
            self::assertStringStartsWith(Seal::PREFIX, (string) $sealed[0]['value']);
        }

        /** a module that got another id: the seal is bound to the owner, so the record does not open */
        public function test_opens_ownerChanged_isFalse(): void
        {
            self::saved()->setOwnerId(self::OTHER)->update(['aa_owner']);

            $moved = Record::load(Record::idFor(self::OWNER, '', 'OPENAI'), Record::class);
            self::assertInstanceOf(Record::class, $moved);
            self::assertFalse($moved->opens());
        }
    }
}
