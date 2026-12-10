<?php

declare(strict_types=1);

namespace Tests\Unit\Optimize;

use AA\Optimize\CheckTtsFields;
use AA\Optimize\CheckTtsRuns;
use AA\Optimize\Finding;
use PHPUnit\Framework\TestCase;

/**
 * State Check of reading items aloud: failed conversions, keys over their monthly limit, tasks the queue
 * does not run (CheckTtsRuns) and fields that can not work (CheckTtsFields) - over rows given, no database.
 */
final class CheckTtsTest extends TestCase
{
    private const NOW    = 1797000000;   // 2026-12-10
    private const SLICE  = '0123456789abcdef0123456789abcdef';
    private const ITEM   = 'cafe0000000000000000000000000001';
    private const ITEM2  = 'cafe0000000000000000000000000002';
    private const FIELD  = 'audio..........1';
    private const KEY    = 'slice:0123456789abcdef0123456789abcdef';
    private const KEY2   = 'install:';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../fixtures/util_shims.php';   // _m(), safe(), get_admin_url()
    }

    /**
     * @param list<array{time: int, selector: string, params: string}> $failures
     * @param list<array{time: int, selector: string, params: string}> $reads
     * @param list<array{selector: string, execute_after: int}>        $tasks
     * @param array<string, array{0: string, 1: string}>               $voices item => [voice, fallback voice]
     * @return Finding[]
     */
    private static function runs(array $failures = [], array $reads = [], array $tasks = [], array $voices = []): array
    {
        return CheckTtsRuns::findingsFor($failures, $reads, $tasks, static fn(string $item, string $field): ?array => $voices[$item] ?? null, self::NOW);
    }

    /** @param Finding[] $findings */
    private static function byKey(array $findings, string $key): ?Finding
    {
        foreach ($findings as $finding) {
            if ($finding->key === $key) {
                return $finding;
            }
        }
        return null;
    }

    /**
     * @param list<array{slice: string, field: string, shown: bool, key: string, writable: bool}> $fields
     * @return Finding[]
     */
    private static function fields(array $fields, ?string $narrow = null): array
    {
        return CheckTtsFields::findingsFor($fields, $narrow, static fn(string $id, bool $link): string => ($link ? 'link:' : '') . $id);
    }

    /** @return array{slice: string, field: string, shown: bool, key: string, writable: bool} */
    private static function field(array $override = []): array
    {
        return $override + ['slice' => self::SLICE, 'field' => self::FIELD, 'shown' => false, 'key' => CheckTtsFields::KEY_OK, 'writable' => true];
    }

    // ------------------------------------------------------------ CheckTtsRuns

    public function test_noTtsField_reportsNothingFound(): void
    {
        foreach ([self::runs(), self::fields([], 'varchar(255)')] as $findings) {
            $this->assertCount(1, $findings);
            $this->assertSame(Finding::OK, $findings[0]->severity);
        }
    }

    public function test_failures_ofTheLastDay_areReportedByKind_capAndOlderLeftOut(): void
    {
        $failures = [
            ['time' => self::NOW - 600, 'selector' => self::KEY, 'params' => 'provider:' . self::ITEM . ':' . self::FIELD],
            ['time' => self::NOW - 7200, 'selector' => self::KEY, 'params' => 'provider:' . self::ITEM2 . ':' . self::FIELD],
            ['time' => self::NOW - 3600, 'selector' => 'none:' . self::SLICE, 'params' => 'key:' . self::ITEM . ':' . self::FIELD],
            ['time' => self::NOW - 3600, 'selector' => self::KEY2, 'params' => 'cap:' . self::ITEM . ':' . self::FIELD],
            ['time' => self::NOW - 2 * 86400, 'selector' => self::KEY, 'params' => 'file:' . self::ITEM . ':' . self::FIELD],
        ];

        $findings = self::runs($failures);

        $provider = self::byKey($findings, 'failed:provider');
        $this->assertNotNull($provider);
        $this->assertSame(2, $provider->count);
        $this->assertSame(self::NOW - 7200, $provider->since);
        $this->assertSame(self::NOW - 600, $provider->last);
        $this->assertSame(self::ITEM, $provider->evidence[0][_m('Item')]);
        $this->assertSame(self::FIELD, $provider->evidence[0][_m('Field')]);

        $key = self::byKey($findings, 'failed:key');
        $this->assertNotNull($key);
        $this->assertSame(Finding::ERROR, $key->severity);
        $this->assertSame(_m('none'), $key->evidence[0][_m('Key')], 'a failure without a key names no key');

        $this->assertNull(self::byKey($findings, 'failed:cap'), 'the limit has its own finding');
        $this->assertNull(self::byKey($findings, 'failed:file'), 'older than a day');
    }

    public function test_capRow_keyWaitsForTheNextMonth(): void
    {
        $failures = [['time' => self::NOW - 5 * 86400, 'selector' => self::KEY2, 'params' => 'cap:' . self::ITEM . ':' . self::FIELD]];
        $reads    = [['time' => self::NOW - 6 * 86400, 'selector' => self::KEY2, 'params' => '4000:cs-CZ-Standard-A:' . self::ITEM2 . ':' . self::FIELD]];

        $finding = self::byKey(self::runs($failures, $reads), 'cap:' . self::KEY2);

        $this->assertNotNull($finding);
        $this->assertSame(Finding::WARNING, $finding->severity);
        $this->assertSame(self::KEY2, $finding->evidence[0][_m('Key')]);
        $this->assertSame('4000', $finding->evidence[0][_m('Characters this month')]);
        $this->assertStringContainsString('fallback voice', $finding->advice);
    }

    public function test_fallbackVoice_keyReachedItsLimit(): void
    {
        $reads = [
            ['time' => self::NOW - 3600, 'selector' => self::KEY, 'params' => '3000:cs-CZ-Standard-B:' . self::ITEM . ':' . self::FIELD],
            ['time' => self::NOW - 7200, 'selector' => self::KEY, 'params' => '2000:cs-CZ-Standard-B:' . self::ITEM2 . ':' . self::FIELD],
            ['time' => self::NOW - 9000, 'selector' => self::KEY, 'params' => '1000:cs-CZ-Chirp3-HD-Achernar:' . self::ITEM2 . ':' . self::FIELD],
        ];
        $voices = [self::ITEM => ['cs-CZ-Chirp3-HD-Achernar', 'cs-CZ-Standard-B'], self::ITEM2 => ['cs-CZ-Chirp3-HD-Achernar', 'cs-CZ-Standard-B']];

        $findings = self::runs([], $reads, [], $voices);

        $finding = self::byKey($findings, 'fallback:' . self::KEY);
        $this->assertNotNull($finding);
        $this->assertSame(Finding::INFO, $finding->severity);
        $this->assertSame('6000', $finding->evidence[0][_m('Characters this month')]);
        $this->assertSame('cs-CZ-Standard-B', $finding->evidence[0][_m('Voice')]);
        $this->assertSame(self::NOW - 7200, $finding->since);
    }

    public function test_fallbackVoice_oneItemAnswersForItsGroup_aGoneOneDoesNot_nameAsLogged(): void
    {
        $reads = [
            ['time' => self::NOW - 3600, 'selector' => self::KEY, 'params' => '3000:cs-CZ-Standard-B:' . self::ITEM . ':' . self::FIELD],
            ['time' => self::NOW - 7200, 'selector' => self::KEY, 'params' => '2000:cs-CZ-Standard-B:' . self::ITEM2 . ':' . self::FIELD],
            ['time' => self::NOW - 9000, 'selector' => self::KEY, 'params' => '1000:cs-CZ-Standard-B:' . self::ITEM2 . ':' . self::FIELD],
        ];
        $asked  = [];
        $voices = static function (string $item, string $field) use (&$asked): ?array {
            $asked[] = $item;
            // the first item is deleted; the log keeps the fallback name without the space
            return ($item === self::ITEM) ? null : ['cs-CZ-Chirp3-HD-Achernar', 'cs-CZ-Standard-B '];
        };

        $findings = CheckTtsRuns::findingsFor([], $reads, [], $voices, self::NOW);

        $this->assertSame([self::ITEM, self::ITEM2], $asked, 'a gone item does not tell, the next one does - and answers for the rest');
        $finding = self::byKey($findings, 'fallback:' . self::KEY);
        $this->assertNotNull($finding);
        $this->assertSame(self::NOW - 9000, $finding->since);
    }

    public function test_readsOfTheSetVoice_areNoFinding(): void
    {
        $reads  = [['time' => self::NOW - 3600, 'selector' => self::KEY, 'params' => '3000:cs-CZ-Chirp3-HD-Achernar:' . self::ITEM . ':' . self::FIELD]];
        $voices = [self::ITEM => ['cs-CZ-Chirp3-HD-Achernar', 'cs-CZ-Chirp3-HD-Achernar']];

        $findings = self::runs([], $reads, [], $voices);

        $this->assertCount(1, $findings);
        $this->assertSame(Finding::OK, $findings[0]->severity, 'a fallback equal to the voice is no fallback');
    }

    public function test_tasks_waitingOverADay_areReported(): void
    {
        $tasks = [
            ['selector' => 'tts-' . self::FIELD . '-' . self::ITEM, 'execute_after' => self::NOW - 3 * 86400],
            ['selector' => 'tts-' . self::FIELD . '-' . self::ITEM2, 'execute_after' => self::NOW - 2 * 86400],
        ];

        $finding = self::byKey(self::runs([], [], $tasks), 'waiting');

        $this->assertNotNull($finding);
        $this->assertSame(Finding::WARNING, $finding->severity);
        $this->assertSame(2, $finding->count);
        $this->assertSame(self::NOW - 3 * 86400, $finding->since);
        $this->assertSame(self::ITEM, $finding->evidence[0][_m('Item')]);
        $this->assertSame(self::FIELD, $finding->evidence[0][_m('Field')]);
    }

    public function test_waitingTasks_whereClause_leavesOutDeferredTasks(): void
    {
        $where = CheckTtsRuns::waitingWhere(self::NOW);

        $this->assertContains(['selector', 'tts-', 'BEGIN'], $where, 'by the index of the selector');
        $this->assertContains(['execute_after', self::NOW - 86400, '<'], $where, 'a task deferred to the next month is due in the future');
    }

    // ------------------------------------------------------------ CheckTtsFields

    public function test_fieldsAllRight_isOk(): void
    {
        $findings = self::fields([self::field()]);

        $this->assertCount(1, $findings);
        $this->assertSame(Finding::OK, $findings[0]->severity);
    }

    public function test_narrowColumn_withATtsField_isReported(): void
    {
        $finding = self::byKey(self::fields([self::field()], 'varchar(255)'), 'column');

        $this->assertNotNull($finding);
        $this->assertSame(Finding::WARNING, $finding->severity);
        $this->assertStringContainsString('varchar(255)', $finding->evidence[0][_m('Column')]);
    }

    public function test_noKey_isAnError(): void
    {
        $finding = self::byKey(self::fields([self::field(['key' => CheckTtsFields::KEY_NONE])]), 'no-key');

        $this->assertNotNull($finding);
        $this->assertSame(Finding::ERROR, $finding->severity);
        $this->assertSame('link:' . self::SLICE, $finding->evidence[0][_m('Slice')]);
        $this->assertStringContainsString(self::FIELD, $finding->evidence[0][_m('Field')]);
    }

    public function test_damagedKey_isAnError(): void
    {
        $finding = self::byKey(self::fields([self::field(['key' => CheckTtsFields::KEY_DAMAGED])]), 'damaged-key');

        $this->assertNotNull($finding);
        $this->assertSame(Finding::ERROR, $finding->severity);
        $this->assertStringContainsString('Keys of services', $finding->advice);
    }

    public function test_fieldShownInTheEditForm_isReported(): void
    {
        $finding = self::byKey(self::fields([self::field(['shown' => true])]), 'shown');

        $this->assertNotNull($finding);
        $this->assertSame(Finding::WARNING, $finding->severity);
    }

    public function test_directoryNotWritable_isAnError(): void
    {
        $finding = self::byKey(self::fields([self::field(['writable' => false])]), 'directory');

        $this->assertNotNull($finding);
        $this->assertSame(Finding::ERROR, $finding->severity);
    }
}
