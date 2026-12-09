<?php

declare(strict_types=1);

// The evidence test saves a Record - an AA_Object (include/statestore.php), whose require chain needs
// the constants include/config.php normally provides.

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

namespace Tests\Unit\Optimize {

    use AA\Credential\Record;
    use AA\Optimize\CheckCredentials;
    use AA\Optimize\Finding;
    use AA\Util\Crypt;
    use AA\Util\Seal;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunInSeparateProcess;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;

    final class CheckCredentialsTest extends TestCase
    {
        private const NOW = 1_800_000_000;
        private const DAY = 86400;
        private const FORMER_SECRET = 'the-secret-of-before-the-change-0123456789';

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../fixtures/util_shims.php';   // _m(), safe()
        }

        /** @return array{module: string, vendor: string, field: string, changed_at: int, expires: int, placed: bool, opens: bool, former: bool} */
        private static function record(bool $opens = true, int $expires = 0, string $vendor = 'OPENAI', bool $placed = true, bool $former = false): array
        {
            return ['module' => 'Example slice', 'vendor' => $vendor, 'field' => '', 'changed_at' => self::NOW - 30 * self::DAY, 'expires' => $expires, 'placed' => $placed, 'opens' => $opens, 'former' => $former];
        }

        /** @param Finding[] $findings @return list<string> */
        private static function severities(array $findings): array
        {
            return array_map(static fn(Finding $f): string => $f->severity, $findings);
        }

        public function test_noRecords_isOk(): void
        {
            self::assertSame([Finding::OK], self::severities(CheckCredentials::findingsFor([], true, self::NOW)));
            self::assertSame([Finding::OK], self::severities(CheckCredentials::findingsFor([], false, self::NOW)), 'no AA_SECRET is CheckSecret\'s matter while nothing needs it');
        }

        public function test_recordsThatOpen_areOk(): void
        {
            $findings = CheckCredentials::findingsFor([self::record(), self::record(vendor: 'GOOGLE')], true, self::NOW);

            self::assertSame([Finding::OK], self::severities($findings));
            self::assertSame(2, $findings[0]->count);
        }

        public function test_recordThatDoesNotOpen_isAnError(): void
        {
            $findings = CheckCredentials::findingsFor([self::record(), self::record(false, vendor: 'GOOGLE')], true, self::NOW);

            self::assertSame([Finding::ERROR], self::severities($findings));
            self::assertSame(1, $findings[0]->count);
            self::assertSame('GOOGLE', $findings[0]->evidence[0]['Service']);
            self::assertSame('Example slice', $findings[0]->evidence[0]['Module']);
            self::assertStringContainsString('again', $findings[0]->advice);
        }

        /** after AA\Optimize\ChangeModuleId - its own finding, which Repair clears once the keys are in again */
        public function test_recordUnderAFormerIdOfItsModule_isARepairableError(): void
        {
            $findings = CheckCredentials::findingsFor([self::record(), self::record(false, vendor: 'GOOGLE', placed: false)], true, self::NOW);

            self::assertSame([Finding::ERROR], self::severities($findings));
            self::assertTrue($findings[0]->repairable);
            self::assertSame('GOOGLE', $findings[0]->evidence[0]['Service']);
            self::assertStringContainsString('another id', $findings[0]->advice);
        }

        /** each would fail to open - one finding says why */
        public function test_recordsWithoutServerSecret_isAnError(): void
        {
            $findings = CheckCredentials::findingsFor([self::record(false), self::record(false, vendor: 'GOOGLE')], false, self::NOW);

            self::assertSame([Finding::ERROR], self::severities($findings));
            self::assertStringContainsString('AA_SECRET', $findings[0]->title);
            self::assertSame(2, $findings[0]->count);
        }

        /** AA_SECRET changed, the former one is in AA_SECRET_OLD: the keys work, Repair seals them anew */
        public function test_recordsSealedWithTheFormerSecret_areARepairableWarning(): void
        {
            $findings = CheckCredentials::findingsFor([self::record(), self::record(vendor: 'GOOGLE', former: true)], true, self::NOW, strlen(self::FORMER_SECRET));

            self::assertSame([Finding::WARNING], self::severities($findings));
            self::assertTrue($findings[0]->repairable);
            self::assertSame(1, $findings[0]->count);
            self::assertSame('GOOGLE', $findings[0]->evidence[0]['Service']);
            self::assertStringContainsString('AA_SECRET_OLD', $findings[0]->advice);
        }

        /** nothing needs the former secret any more - it should leave config.php */
        public function test_formerSecretNoKeyNeeds_isToBeRemoved(): void
        {
            foreach ([[self::record()], []] as $records) {
                $findings = CheckCredentials::findingsFor($records, true, self::NOW, strlen(self::FORMER_SECRET));
                self::assertSame([Finding::INFO], self::severities($findings));
                self::assertStringContainsString('AA_SECRET_OLD', $findings[0]->title);
            }
        }

        /** keys that open with neither secret: the former one in config.php may be the wrong one - no advice to remove it */
        public function test_formerSecretAndRecordsThatDoNotOpen_isOnlyTheError(): void
        {
            $findings = CheckCredentials::findingsFor([self::record(false)], true, self::NOW, strlen(self::FORMER_SECRET));

            self::assertSame([Finding::ERROR], self::severities($findings));
            self::assertStringContainsString('AA_SECRET_OLD', $findings[0]->advice, 'the way without entering the keys again');
        }

        public function test_formerSecretTooShort_isAWarning(): void
        {
            $findings = CheckCredentials::findingsFor([self::record()], true, self::NOW, 5);

            self::assertSame([Finding::WARNING], self::severities($findings));
            self::assertStringContainsString('AA_SECRET_OLD', $findings[0]->title);
            self::assertSame([Finding::OK], self::severities(CheckCredentials::findingsFor([self::record()], true, self::NOW, 0)));
        }

        /** Repair over the store: the keys sealed with the former secret get the current one - who set them and
         *  when stays, and nothing is logged as a new key. AA_SECRET and AA_SECRET_OLD are constants. */
        #[RunInSeparateProcess]
        #[PreserveGlobalState(false)]
        public function test_repair_sealsTheKeysOfTheFormerSecretAnew(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
            define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');
            define('AA_SECRET_OLD', self::FORMER_SECRET);
            [$old, $new] = ['a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', 'b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1'];
            TableDb::reset();
            TableDb::$answer     = static fn(string $sql): ?array => str_contains($sql, 'AS unpackid') ? [] : TableDb::objectLoad($sql);
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb()];
            foreach ([$old, $new] as $owner) {
                $record = Record::make($owner, '', 'OPENAI');
                $record->setKeys(['' => 'sk-example-checked-key-9876'], 'uid-7', 1_700_000_000, 1_900_000_000);
                $record->save();
            }
            // as the record of $old was sealed while AA_SECRET_OLD was the AA_SECRET
            $id     = Record::idFor($old, '', 'OPENAI');
            $sealed = static fn(): string => (string) current(array_column(array_filter(TableDb::rows('object_text'), static fn(array $row): bool => ($row['object_id'] === $id) && ($row['property'] === 'sealed')), 'value'));
            $opens  = static fn(string $secret): bool => is_string(Crypt::decryptAesGcm(substr($sealed(), strlen(Seal::PREFIX)), hash_hkdf('sha256', $secret, 32, 'aa:' . \AA_Object::SECRET_PURPOSE), "$id\n$old\nsealed"));
            foreach (TableDb::$tables['object_text'] as $i => $row) {
                if (($row['object_id'] === $id) && ($row['property'] === 'sealed')) {
                    TableDb::$tables['object_text'][$i]['value'] = Seal::PREFIX . Crypt::encryptAesGcm('{"":"sk-example-former-key-1234"}', hash_hkdf('sha256', self::FORMER_SECRET, 32, 'aa:' . \AA_Object::SECRET_PURPOSE), "$id\n$old\nsealed");
                }
            }
            self::assertTrue($opens(self::FORMER_SECRET));
            self::assertFalse($opens(AA_SECRET));

            $findings = (new CheckCredentials())->findings();
            self::assertSame([Finding::WARNING], self::severities($findings));
            self::assertSame(1, $findings[0]->count);
            self::assertTrue($findings[0]->repairable);
            $log_before = count(TableDb::rows('log'));

            self::assertTrue((new CheckCredentials())->repair());

            self::assertTrue($opens(AA_SECRET), 'sealed with the current secret');
            self::assertFalse($opens(self::FORMER_SECRET));
            $record = Record::find($old, '', 'OPENAI');
            self::assertSame('sk-example-former-key-1234', $record->keys()['']->reveal());
            self::assertSame(['uid-7', 1_700_000_000, 1_900_000_000], [$record->changedBy(), $record->changedAt(), $record->expires()], 'nobody entered the keys anew');
            $logged = array_slice(TableDb::rows('log'), $log_before);
            self::assertSame(['KEY_SEAL'], array_column($logged, 'type'));
            self::assertStringNotContainsString('1234', serialize($logged));
            self::assertSame([Finding::INFO], self::severities((new CheckCredentials())->findings()), 'AA_SECRET_OLD can leave config.php');
            self::assertTrue((new CheckCredentials())->repair(), 'nothing left to seal');
            self::assertSame(['KEY_SEAL'], array_column(array_slice(TableDb::rows('log'), $log_before), 'type'));
        }

        public function test_expiringWithin14Days_isAWarning(): void
        {
            $findings = CheckCredentials::findingsFor([
                self::record(expires: self::NOW + 13 * self::DAY),
                self::record(expires: self::NOW - self::DAY, vendor: 'GOOGLE'),
                self::record(expires: self::NOW + 15 * self::DAY, vendor: 'MATOMO'),
                self::record(false, self::NOW + self::DAY, 'DATAFORSEO'),
            ], true, self::NOW);

            self::assertSame([Finding::ERROR, Finding::WARNING], self::severities($findings));
            self::assertSame(['OPENAI', 'GOOGLE'], array_column($findings[1]->evidence, 'Service'));
            self::assertSame(date('Y-m-d', self::NOW - self::DAY), $findings[1]->evidence[1]['Expires']);
        }

        /** The check over the store: it finds the records by their class, and Repair removes only the ones
         *  under a former id of their module - and only once the module has its keys again, else the
         *  service would quietly take the website's or the server's key. AA_SECRET is a constant. */
        #[RunInSeparateProcess]
        #[PreserveGlobalState(false)]
        public function test_records_andRepair_overTheStore(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
            define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');
            [$module, $moved, $former] = ['a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', 'b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1', 'c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1'];
            TableDb::reset();
            TableDb::$answer     = static fn(string $sql): ?array => str_contains($sql, 'AS unpackid') ? [] : TableDb::objectLoad($sql);
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb()];
            foreach ([$module, $former] as $owner) {
                $record = Record::make($owner, '', 'OPENAI');
                $record->setKeys(['' => 'sk-example-checked-key-9876'], 'uid-1', time(), 0);
                $record->save();
            }
            foreach (TableDb::$tables['object_text'] as $i => $row) {      // as AA\Optimize\ChangeModuleId leaves it
                if ($row['value'] === $former) {
                    TableDb::$tables['object_text'][$i]['value'] = $moved;
                }
            }
            foreach (['aa_type' => 'AA_Set', 'aa_owner' => $module, 'vendor' => 'OPENAI'] as $property => $value) {   // not a record
                TableDb::$tables['object_text'][] = ['id' => 900000 + count(TableDb::$tables['object_text']), 'object_id' => md5('a set'), 'property' => $property, 'priority' => 0, 'value' => $value, 'flag' => null];
            }

            $findings = (new CheckCredentials())->findings();
            self::assertSame([Finding::ERROR], self::severities($findings));
            self::assertSame(1, $findings[0]->count);
            self::assertTrue($findings[0]->repairable);

            $stray = Record::idFor($former, '', 'OPENAI');
            self::assertTrue((new CheckCredentials())->repair());
            self::assertContains($stray, array_column(TableDb::rows('object_text'), 'object_id'), 'kept while the module has no keys of the service');

            $again = Record::make($moved, '', 'OPENAI');
            $again->setKeys(['' => 'sk-example-entered-again-5432'], 'uid-1', time(), 0);
            $again->save();
            self::assertTrue((new CheckCredentials())->repair());

            $left = array_unique(array_column(TableDb::rows('object_text'), 'object_id'));
            self::assertEqualsCanonicalizing([Record::idFor($module, '', 'OPENAI'), Record::idFor($moved, '', 'OPENAI'), md5('a set')], array_values($left));
            $after = (new CheckCredentials())->findings();
            self::assertSame([Finding::OK], self::severities($after));
            self::assertSame(2, $after[0]->count);
        }

        /** The whole check over a stored record: it names the module and the service, never the key nor
         *  its end, which a key page shows to the people who may manage it. AA_SECRET is a constant. */
        #[RunInSeparateProcess]
        #[PreserveGlobalState(false)]
        public function test_evidence_holdsNoKeyAndNoHint(): void
        {
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
            define('AA_SECRET', 'a-long-random-string-of-at-least-32-bytes');
            $module = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
            TableDb::reset();
            TableDb::$answer     = static fn(string $sql): ?array => str_contains($sql, 'AS unpackid') ? [['unpackid' => $module, 'name' => 'Example <slice>']] : TableDb::objectLoad($sql);
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb()];
            $record = Record::make($module, '', 'OPENAI');
            $record->setKeys(['' => 'sk-example-checked-key-9876'], 'uid-1', time(), time() + 86400);
            $record->save();

            $findings = (new CheckCredentials())->findings();

            self::assertSame([Finding::WARNING], self::severities($findings));
            self::assertSame('Example &lt;slice&gt;', $findings[0]->evidence[0]['Module']);
            $shown = serialize($findings);
            self::assertStringNotContainsString('sk-example', $shown);
            self::assertStringNotContainsString('9876', $shown, 'not even the hint');
            self::assertStringNotContainsString('v1:', $shown, 'nor the sealed text');
        }
    }
}
