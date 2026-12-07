<?php

declare(strict_types=1);

namespace Tests\Unit\Optimize;

use AA\IO\ImportFile;
use AA\Optimize\AbstractOptimize;
use AA\Optimize\CheckImportFiles;
use AA\Optimize\Finding;
use AA_Slice;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Central\Package\Fixtures\TableDb;
use Tests\Unit\Later\Fixtures\BatchRunTables;
use Tests\Unit\Legacy\Fixtures\FakeSlice;

require_once __DIR__ . '/../Later/Fixtures/BatchRunTables.php';

/**
 * CheckImportFiles: import files a week old in the upload directories of the slices - the waiting
 * file of an import nobody ran, the file of a run in error nobody went on with. Each test in its own
 * process: FakeSlice loads include/locsess.php.
 */
#[RunTestsInSeparateProcesses]
final class CheckImportFilesTest extends TestCase
{
    use BatchRunTables {
        setUp as private tablesSetUp;
        tearDown as private tablesTearDown;
    }

    private const SLICE = '5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b5b';
    /** a slice without imports */
    private const OTHER = '6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c';

    protected function setUp(): void
    {
        $this->tablesSetUp();
        new FakeSlice(self::SLICE);
        new FakeSlice(self::OTHER);
        TableDb::$answer = static fn(string $sql): ?array => str_contains($sql, 'FROM `module`')
            ? [['unpackid' => self::SLICE, 'name' => 'News <b>', 'fileman_dir' => ''], ['unpackid' => self::OTHER, 'name' => 'Events', 'fileman_dir' => '']]
            : null;
    }

    protected function tearDown(): void
    {
        foreach ([self::SLICE, self::OTHER] as $slice) {
            $dir = AA_Slice::uploadPathOf($slice, '');
            array_map('unlink', glob("$dir/*") ?: []);
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
        $this->tablesTearDown();
    }

    public function test_extendedOnly(): void
    {
        $this->assertSame([AbstractOptimize::CHECK_EXTENDED], CheckImportFiles::types());
    }

    public function test_findings_oldFile_isAWarning(): void
    {
        self::file(self::SLICE, 8);
        self::file(self::SLICE, 30);
        self::file(self::SLICE, 1);

        $findings = (new CheckImportFiles())->findings();

        $this->assertCount(1, $findings);
        $this->assertSame([Finding::WARNING, 2, true, 'News <b>'], [$findings[0]->severity, $findings[0]->count, $findings[0]->repairable, $findings[0]->place]);
        $this->assertSame(safe('News <b>'), $findings[0]->evidence[0][_m('Slice')]);
    }

    public function test_findings_freshFile_isNothing(): void
    {
        self::file(self::SLICE, 6);
        self::file(self::OTHER, 0);

        $this->assertSame([Finding::OK], array_map(static fn(Finding $f): string => $f->severity, (new CheckImportFiles())->findings()));
    }

    /** the file of a deleted import lies in a slice that may have no import any more */
    public function test_findings_sliceWithoutImports_isScannedToo(): void
    {
        self::file(self::OTHER, 10);

        $findings = (new CheckImportFiles())->findings();

        $this->assertSame([Finding::WARNING, 'Events'], [$findings[0]->severity, $findings[0]->place]);
    }

    /** a slice whose upload directory was never made is no finding, and the check does not make it */
    public function test_findings_noUploadDirectory_isNothing(): void
    {
        $dir = AA_Slice::uploadPathOf(self::OTHER, '');
        self::assertDirectoryDoesNotExist($dir);

        $this->assertSame(Finding::OK, (new CheckImportFiles())->findings()[0]->severity);
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_repair_deletesOnlyOldImportFiles(): void
    {
        $old   = self::file(self::SLICE, 8);
        $fresh = self::file(self::SLICE, 2);
        $other = self::file(self::OTHER, 9);
        $photo = AA_Slice::uploadPathOf(self::SLICE, '') . '/photo_' . str_repeat('ab', 16) . '_' . date('mdY', time() - 30 * 86400);
        file_put_contents($photo, 'x');

        $this->assertTrue((new CheckImportFiles())->repair());

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($other);
        $this->assertFileExists($fresh);
        $this->assertFileExists($photo);
        $this->assertSame(Finding::OK, (new CheckImportFiles())->findings()[0]->severity);
    }

    /** @return string the path of an import file of $slice dated $days ago */
    private static function file(string $slice, int $days): string
    {
        $dir = AA_Slice::uploadPathOf($slice, '');
        if (!is_dir($dir)) {
            mkdir($dir);
        }
        $path = $dir . '/' . ImportFile::PREFIX . '_' . bin2hex(random_bytes(16)) . '_' . date('mdY', time() - $days * 86400);
        file_put_contents($path, 'a;b');
        return $path;
    }
}
