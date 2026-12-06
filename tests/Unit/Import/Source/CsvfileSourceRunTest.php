<?php

declare(strict_types=1);

namespace Tests\Unit\Import\Source;

use AA\Import\Definition;
use AA\Import\Mapping;
use AA\Import\Run;
use AA\Import\RunCursor;
use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Import\Fixtures\RunSteps;
use Tests\Unit\Import\Fixtures\TestRun;

require_once __DIR__ . '/../fixtures/RunSteps.php';

/**
 * CsvfileSource through the whole run - Run, the uploaded file, Mapping and the Saver - with savers
 * that record what they would store. Each test in its own process: FakeSlice loads include/locsess.php.
 */
#[RunTestsInSeparateProcesses]
final class CsvfileSourceRunTest extends TestCase
{
    use RunSteps {
        setUp as private stepsSetUp;
        tearDown as private stepsTearDown;
    }

    private string $name = '';

    protected function setUp(): void
    {
        $this->stepsSetUp();
        $this->name = ImportFile::newName();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob(ImportFile::dirOf(self::SLICE) . '/' . ImportFile::PREFIX . '_*') ?: []);
        $this->stepsTearDown();
    }

    /** the mapping made on the page: two columns copied, Kód the key */
    private static function mapping(): Mapping
    {
        $copy = static fn(string $field, string $column): array => ['to' => $field, 't' => 'copyfield', 'p' => ['field2copy' => $column]];
        return new Mapping([$copy('headline........', 'Název'), $copy('relation........', 'Kód')], ['relation........']);
    }

    /** a definition of the source and a run of the uploaded $csv, started as Service starts one */
    private function startUpload(string $csv): TestRun
    {
        file_put_contents(ImportFile::dirOf(self::SLICE) . '/' . $this->name, $csv);
        $mapping = self::mapping();
        $def     = new Definition();
        $def->setNew(self::DEF, self::SLICE, 'csv');
        foreach (['source' => 'core:csvfile', 'settings' => '{}', 'mapping' => $mapping->toJson(), 'key_fields' => json_encode($mapping->keyFields, JSON_THROW_ON_ERROR), 'store_mode' => 'update/insert', 'enabled' => '1'] as $property => $value) {
            $def->setProperty($property, $value);
        }
        self::assertSame(self::DEF, $def->save());

        return DB_AA::transaction(fn() => TestRun::start([
            'subject' => self::DEF, 'user' => self::USER, 'position' => RunCursor::START, 'mode' => 'run', 'dry' => '', 'limit' => '',
            'snapshot' => json_encode($def->snapshot(), JSON_THROW_ON_ERROR), 'stream_keys' => '["csv"]', 'trigger' => Run::UPLOAD, 'upload' => $this->name,
        ]));
    }

    /** a file Excel saved in windows-1250: every row stored in UTF-8, and the run says how it read it */
    public function test_run_storesTheRowsOfTheFile(): void
    {
        $run = $this->startUpload("N\xE1zev,K\xF3d\nPlze\xF2,CZ032\n\n\x8E\xEF\xE1r,CZ063\n");

        self::runAll($run->getId());

        self::assertSame(['done', ''], self::errorOf($run->getId()));
        self::assertSame(['Plzeň', 'Žďár'], TestRun::storedValues('headline........'));
        self::assertSame(['CZ032', 'CZ063'], TestRun::storedValues('relation........'));
        self::assertStringContainsString('ENCODING', (string) (self::stored($run->getId())['remarks'] ?? ''));
        self::assertFileDoesNotExist(ImportFile::dirOf(self::SLICE) . '/' . $this->name, 'the file goes with the finished run');
    }

    public function test_run_copiedColumnMissing_stopsOnTheCheck(): void
    {
        $run = $this->startUpload("Name,Kod\nPraha,CZ010\n");

        self::runAll($run->getId());

        self::assertSame(['error', 'COLUMNS'], self::errorOf($run->getId()));
        self::assertSame([], TestRun::stored());
    }
}
