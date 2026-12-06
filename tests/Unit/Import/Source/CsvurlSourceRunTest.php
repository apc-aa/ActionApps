<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Source;

use AA\Import\Definition;
use AA\Import\Mapping;
use AA\Import\RunCursor;
use AA\Import\Source\CsvurlSource;
use AA\Import\StreamState;
use AA\IO\DB\DB_AA;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Unit\Import\Fixtures\RunSteps;
use Tests\Unit\Import\Fixtures\TestRun;

require_once __DIR__ . '/../fixtures/RunSteps.php';

/**
 * CsvurlSource through the whole run - Run, ParamsGrabber, Mapping and the Saver - with savers that
 * record what they would store. Each test in its own process: FakeSlice loads include/locsess.php.
 */
#[RunTestsInSeparateProcesses]
final class CsvurlSourceRunTest extends TestCase
{
    use RunSteps;

    private const URL = 'https://1.1.1.1/data.csv';

    private const SETTINGS = ['url' => self::URL];

    /** the mapping made on the page: three columns copied, Code the key */
    private static function mapping(): Mapping
    {
        $copy = static fn(string $field, string $column): array => ['to' => $field, 't' => 'copyfield', 'p' => ['field2copy' => $column]];
        return new Mapping([$copy('headline........', 'Name'), $copy('relation........', 'Code'), $copy('text...........1', 'Note')], ['relation........']);
    }

    /** a definition with $mapping and a run of it, started as Service starts one */
    private static function startCsv(string $csv, string $mode = 'run', bool $dry = false, ?Mapping $mapping = null): TestRun
    {
        TestRun::$http   = static fn(): MockResponse => new MockResponse($csv);
        TestRun::$source = CsvurlSource::fromSettings(self::SETTINGS);
        $mapping       ??= self::mapping();
        $def             = new Definition();
        $def->setNew(self::DEF, self::SLICE, 'csv');
        foreach (['source' => 'core:csvurl', 'settings' => json_encode(self::SETTINGS, JSON_THROW_ON_ERROR), 'mapping' => $mapping->toJson(), 'key_fields' => json_encode($mapping->keyFields, JSON_THROW_ON_ERROR), 'store_mode' => 'update/insert', 'enabled' => '1'] as $property => $value) {
            $def->setProperty($property, $value);
        }
        self::assertSame(self::DEF, $def->save());

        return DB_AA::transaction(static fn() => TestRun::start([
            'subject' => self::DEF, 'user' => self::USER, 'position' => RunCursor::START, 'mode' => $mode, 'dry' => $dry ? '1' : '', 'limit' => '',
            'snapshot' => json_encode($def->snapshot(), JSON_THROW_ON_ERROR), 'stream_keys' => '["csv"]', 'trigger' => 'manual',
        ]));
    }

    /** the first row lacks a column the mapping copies: the run stops before it stores '' into that field of every item */
    public function test_run_copiedColumnMissing_stopsOnTheCheck(): void
    {
        $run = self::startCsv("Name,Kod,Note\nA,K1,a\n");

        self::runAll($run->getId());

        self::assertSame(['error', 'COLUMNS'], self::errorOf($run->getId()));
        self::assertSame([], TestRun::storedValues('headline........'));
    }

    /** a web page in place of the file stops an import at its check and a dry run at its first job - neither reads it as rows */
    public function test_run_webPageInPlaceOfTheFile_stops(): void
    {
        foreach ([false, true] as $dry) {
            $run = self::startCsv("<!DOCTYPE html>\n<html><body>Not found</body></html>\n", 'run', $dry);

            self::runAll($run->getId());

            self::assertSame(['error', 'SOURCE'], self::errorOf($run->getId()), $dry ? 'dry run' : 'import');
            self::assertSame('web_page', self::stored((string) $run->getId())['error_detail'] ?? '');
            self::assertSame([], TestRun::get((string) $run->getId())?->pairs() ?? []);
            self::assertSame([], TestRun::storedValues('headline........'));
        }
    }

    /** a dry run needs no key: it reads the columns of the source for a mapping that is not written yet */
    public function test_dryRun_mappingNotWrittenYet_readsTheColumns(): void
    {
        $run = self::startCsv("Name,Code,Note\nA,K1,a\nB,K2,b\n", 'run', true, new Mapping([]));

        self::runAll($run->getId());

        self::assertSame(['done', ''], self::errorOf($run->getId()));
        $pairs = TestRun::get((string) $run->getId())?->pairs() ?? [];
        self::assertSame([['Name' => 'A', 'Code' => 'K1', 'Note' => 'a'], ['Name' => 'B', 'Code' => 'K2', 'Note' => 'b']], array_column($pairs, 'source'));
        self::assertSame(['NO_KEY', 'NO_KEY'], array_column($pairs, 'why'));
        self::assertSame([], TestRun::storedValues('headline........'));
    }

    /** an import is not a dry run: without a key it does not start */
    public function test_run_mappingWithoutKey_stopsAsBefore(): void
    {
        $run = self::startCsv("Name,Code,Note\nA,K1,a\n", 'run', false, new Mapping([]));

        self::runAll($run->getId());

        self::assertSame(['error', 'DEFINITION'], self::errorOf($run->getId()));
    }

    public function test_run_overSeveralSteps(): void
    {
        $csv = "Name,Code,Note\nA,K1,a\nB,K2,b\nC,K3,c\nD,K4,d\nE,K5,e\n";
        TestRun::$itemSeconds = 10.0;
        $run = self::startCsv($csv);

        $steps = self::runAll($run->getId());

        self::assertSame(['done', ''], self::errorOf($run->getId()));
        self::assertGreaterThan(1, count($steps));
        self::assertSame(['A', 'B', 'C', 'D', 'E'], TestRun::storedValues('headline........'));
        self::assertSame(['K1', 'K2', 'K3', 'K4', 'K5'], TestRun::storedValues('relation........'));
        self::assertSame(sha1($csv), StreamState::forDefinition(self::DEF)?->versionOf('csv'));
    }

    // Excel's BOM, blank lines and markup in a cell: every row stored, as plain text
    public function test_run_excelFileStoredPlain(): void
    {
        $csv = "\xEF\xBB\xBFName,Code,Note\nA,K1,<b>x</b> _#HEADLINE {sql:1}\n\nB,K2,y\n\n";
        $run = self::startCsv($csv);

        self::runAll($run->getId());

        self::assertSame(['done', ''], self::errorOf($run->getId()));
        self::assertSame(['K1', 'K2'], TestRun::storedValues('relation........'));
        self::assertSame(['<b>x</b> _#HEADLINE {sql:1}', 'y'], TestRun::storedValues('text...........1'));
        $flag = (int) (TestRun::$savers[0]->stored[0]['content']->getContent()['text...........1'][0]['flag'] ?? 0);
        self::assertSame(0, $flag & FLAG_HTML, 'plain text');
        self::assertSame(sha1($csv), StreamState::forDefinition(self::DEF)?->versionOf('csv'), 'no row failed, so the version is stored');
    }

    public function test_run_fileOverMaxBytesRefused(): void
    {
        $run = self::startCsv("Name,Code,Note\n" . str_repeat("A,K1,a\n", intdiv(CsvurlSource::MAX_BYTES, 7) + 1), dry: true);

        self::runAll($run->getId());

        self::assertSame(['error', 'SOURCE'], self::errorOf($run->getId()));
        self::assertSame([], TestRun::stored());
    }

    public function test_changed_unchangedFileNotFetchedAgain(): void
    {
        $csv = "Name,Code,Note\nA,K1,a\n";
        self::runAll(self::startCsv($csv, 'changed')->getId());
        $requests = count(TestRun::$requests);
        TestRun::$savers = [];

        $run = self::startCsv($csv, 'changed');
        self::runAll($run->getId());

        self::assertSame(['done', ''], self::errorOf($run->getId()));
        self::assertSame(1, count(TestRun::$requests) - $requests, 'check() and probe() of one step download once');
        self::assertSame([], TestRun::stored());
    }

    public function test_changedRun_checkProbeAndJobInOneStep_downloadOnce(): void
    {
        $run = self::startCsv("Name,Code,Note\nA,K1,a\nB,K2,b\n", 'changed');

        $steps = self::runAll($run->getId());

        self::assertSame(['done', ''], self::errorOf($run->getId()));
        self::assertCount(1, $steps);
        self::assertSame(['A', 'B'], TestRun::storedValues('headline........'));
        self::assertSame(['GET ' . self::URL], TestRun::$requests);
    }

    // the file may change between steps; a step keeps nothing for the next one
    public function test_nextStep_downloadsAgain(): void
    {
        TestRun::$itemSeconds = 10.0;
        self::startCsv("Name,Code,Note\nA,K1,a\nB,K2,b\nC,K3,c\nD,K4,d\nE,K5,e\n", 'changed');

        self::runOne();
        self::assertCount(1, TestRun::$requests);
        self::runOne();
        self::assertCount(2, TestRun::$requests);
    }
}
