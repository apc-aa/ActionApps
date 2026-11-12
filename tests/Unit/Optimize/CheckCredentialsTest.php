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
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunInSeparateProcess;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;

    final class CheckCredentialsTest extends TestCase
    {
        private const NOW = 1_800_000_000;
        private const DAY = 86400;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../fixtures/util_shims.php';   // _m(), safe()
        }

        /** @return array{module: string, vendor: string, field: string, changed_at: int, expires: int, opens: bool} */
        private static function record(bool $opens = true, int $expires = 0, string $vendor = 'OPENAI'): array
        {
            return ['module' => 'Example slice', 'vendor' => $vendor, 'field' => '', 'changed_at' => self::NOW - 30 * self::DAY, 'expires' => $expires, 'opens' => $opens];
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

        /** each would fail to open - one finding says why */
        public function test_recordsWithoutServerSecret_isAnError(): void
        {
            $findings = CheckCredentials::findingsFor([self::record(false), self::record(false, vendor: 'GOOGLE')], false, self::NOW);

            self::assertSame([Finding::ERROR], self::severities($findings));
            self::assertStringContainsString('AA_SECRET', $findings[0]->title);
            self::assertSame(2, $findings[0]->count);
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
