<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\Context;
use AA\Import\Run;
use AA\Import\Stream;
use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use AA\IO\SourceRefused;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Import\Fixtures\RunSteps;
use Tests\Unit\Import\Fixtures\TestRun;

require_once __DIR__ . '/fixtures/RunSteps.php';

/**
 * A run fed by an uploaded file: whoever may upload one controls it, the page that shows it runs
 * its steps, each step reads the file from the upload directory of the slice, and the file goes
 * when the run finishes - a run in error keeps it, it may go on. Each test in its own process, as
 * RunWorkTest.
 */
#[RunTestsInSeparateProcesses]
final class RunUploadTest extends TestCase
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
        file_put_contents(self::dir() . '/' . $this->name, 'zprava');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob(self::dir() . '/' . ImportFile::PREFIX . '_*') ?: []);
        $this->stepsTearDown();
    }

    public function test_mayControl_uploadRun_editorMay(): void
    {
        $run = $this->uploadRun(self::source(streams: 1, jobs: 1, items: 1));
        self::perms(PS_EDIT_ALL_ITEMS, '');

        self::assertTrue($run->mayControl(AuthGetUid()));

        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS);
        self::assertFalse($run->mayControl(AuthGetUid()));
        self::perms(PS_FEEDING, '');
        self::assertTrue($run->mayControl(AuthGetUid()), 'who manages the imports, as for any run');
    }

    public function test_mayControl_manualRun_editorMayNot(): void
    {
        $run = self::startRun(self::source(streams: 1, jobs: 1, items: 1));
        self::perms(PS_EDIT_ALL_ITEMS, '');

        self::assertFalse($run->mayControl(AuthGetUid()));
    }

    public function test_stepsFromPage_onlyForUploadRuns(): void
    {
        $fromPage = new \ReflectionMethod(Run::class, 'stepsFromPage');

        self::assertTrue($fromPage->invoke(new Run(['trigger' => Run::UPLOAD])));
        foreach (['manual', 'plan:' . str_repeat('7d', 16), ''] as $trigger) {
            self::assertFalse($fromPage->invoke(new Run(['trigger' => $trigger])), $trigger);
        }
    }

    public function test_work_readsTheFileOfTheRun(): void
    {
        $source = self::source(streams: 1, jobs: 1, items: 1);
        $read   = [];
        $source->onJobs = static function (Stream $stream, Context $ctx) use (&$read): void {
            $read[] = $ctx->upload();
        };
        $run = $this->uploadRun($source);

        self::runAll($run->getId());

        self::assertSame(['zprava'], $read);
    }

    public function test_afterClose_deletesTheFile(): void
    {
        $run = $this->uploadRun(self::source(streams: 1, jobs: 1, items: 1));

        self::runAll($run->getId());

        self::assertSame(Run::DONE, self::stored($run->getId())['state']);
        self::assertFileDoesNotExist(self::dir() . '/' . $this->name);
    }

    public function test_afterClose_endedRun_deletesTheFile(): void
    {
        $run = $this->uploadRun(self::source(streams: 1, jobs: 1, items: 1));
        DB_AA::transaction(static fn() => TestRun::lockForUpdate($run->getId())?->end(AuthGetUid()));
        self::assertFileExists(self::dir() . '/' . $this->name, 'a step may still read it');

        while (self::queue()) {
            self::runOne();
        }

        self::assertFileDoesNotExist(self::dir() . '/' . $this->name);
    }

    public function test_runInError_keepsTheFile(): void
    {
        $source         = self::source(streams: 1, jobs: 1, items: 1);
        $source->onJobs = static fn(Stream $stream, Context $ctx) => throw new SourceRefused('SOURCE', 'Not a file of the agency');
        $run            = $this->uploadRun($source);

        self::runAll($run->getId());

        self::assertSame([Run::ERROR, 'SOURCE'], self::errorOf($run->getId()));
        self::assertFileExists(self::dir() . '/' . $this->name);
    }

    /** the step ran on a server the file has not reached yet: it tries again */
    public function test_work_fileNotOnThisServer_retries(): void
    {
        $source         = self::source(streams: 1, jobs: 1, items: 1);
        $source->onJobs = static fn(Stream $stream, Context $ctx) => $ctx->upload();
        $run            = $this->uploadRun($source);
        unlink(self::dir() . '/' . $this->name);

        self::runOne();

        $stored = self::stored($run->getId());
        self::assertSame([Run::RUNNING, '1', 'NO_UPLOAD'], [$stored['state'], $stored['failures'], $stored['retry_code'] ?? '']);
    }

    private function uploadRun(\Tests\Unit\Import\Fixtures\ScriptedSource $source): TestRun
    {
        return self::startRun($source, ['trigger' => Run::UPLOAD, 'upload' => $this->name]);
    }

    private static function dir(): string
    {
        return ImportFile::dirOf(self::SLICE);
    }
}
