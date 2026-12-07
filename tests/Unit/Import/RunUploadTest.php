<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\Context;
use AA\Import\Run;
use AA\Import\Stream;
use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use AA\IO\SourceRefused;
use AA\Later\ScheduleAaTasks;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Central\Package\Fixtures\TableDb;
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

    /** whoever manages the feeding runs the mapping of passwords he set up - the right of who started
     *  the run, read at every step from the perm storage, not the session of the page that steps it */
    public function test_password_runOfTheFeedingAdmin_storesThePassword(): void
    {
        self::withPassword();
        self::starterPerms(PS_FEEDING . PS_EDIT_ALL_ITEMS);
        $run = $this->passwordRun();
        self::perms(PS_EDIT_ALL_ITEMS, '');

        self::runAll($run->getId());

        self::assertSame(Run::DONE, self::stored($run->getId())['state']);
        self::assertSame(['AA_PASSWD:v-s1#:a-1'], TestRun::storedValues('password........'), 'the password for the insert function to hash');
    }

    /** an editor's file never sets the passwords of readers, even through the mapping of the admin - the
     *  same holds for a starter who lost the right since */
    public function test_password_runOfAnEditor_refusedBeforeAnyStore(): void
    {
        self::withPassword();
        self::starterPerms(PS_EDIT_ALL_ITEMS);
        $run = $this->passwordRun();
        self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, '');

        self::runAll($run->getId());

        self::assertSame([Run::ERROR, 'DEFINITION'], self::errorOf($run->getId()));
        self::assertSame([], TestRun::stored());
    }

    /** the date of posting a file gives is stored only in the run of whoever manages the feeding - read from the
     *  perm storage at every step: an editor's file backdates no item */
    public function test_postDate_onlyInTheRunOfTheFeedingAdmin(): void
    {
        foreach ([PS_FEEDING . PS_EDIT_ALL_ITEMS => true, PS_EDIT_ALL_ITEMS => false] as $perms => $given) {
            self::starterPerms((string) $perms);
            TestRun::$savers = [];
            $run = self::startRun(self::source(streams: 1, jobs: 1, items: 1), ['trigger' => Run::UPLOAD, 'upload' => $this->name]);
            self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, '');

            self::runAll($run->getId());

            self::assertSame([$given], array_map(static fn(array $s): bool => $s['flags'][5] ?? false, array_merge(...array_map(static fn($s): array => $s->stored, TestRun::$savers))), (string) $perms);
        }
    }

    /** the run of an admin's file with the mapping of passwords, its file uploaded */
    private function passwordRun(): TestRun
    {
        return self::startRun(self::source(streams: 1, jobs: 1, items: 1), ['trigger' => Run::UPLOAD, 'upload' => $this->name], [
            'mapping' => '{"rows":[{"to":"relation........","t":"copyfield","p":{"field2copy":"key"}},{"to":"password........","t":"copyfield","p":{"field2copy":"val"}}]}',
        ]);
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

    public function test_close_manualRun_writesOneLogRow(): void
    {
        $run = self::startRun(self::source(streams: 1, jobs: 1, items: 2));

        self::runAll($run->getId());

        self::assertSame(Run::DONE, self::stored($run->getId())['state']);
        self::assertSame([['Import_' . self::DEF, 'Importrun:' . self::SLICE . ':custom#:scripted:manual:' . self::USER . ':2:0:0:0:0']], self::runRows());
    }

    public function test_close_uploadRun_writesOneLogRow(): void
    {
        $run = $this->uploadRun(self::source(streams: 1, jobs: 1, items: 1));

        self::runAll($run->getId());

        self::assertSame([['Import_' . self::DEF, 'Importrun:' . self::SLICE . ':custom#:scripted:upload:' . self::USER . ':1:0:0:0:0']], self::runRows());
    }

    /** the queue repeats the close of a run whose process died */
    public function test_close_twice_writesOneLogRow(): void
    {
        $run = self::startRun(self::source(streams: 1, jobs: 1, items: 1));
        self::runAll($run->getId());

        (new \ReflectionMethod(Run::class, 'afterClose'))->invoke(TestRun::get($run->getId()), Run::DONE);

        self::assertCount(1, self::runRows());
    }

    public function test_close_plannedRun_writesNone(): void
    {
        $run = self::startRun(self::source(streams: 1, jobs: 1, items: 1), ['trigger' => 'plan:' . str_repeat('7d', 16)]);

        self::runAll($run->getId());

        self::assertSame(Run::DONE, self::stored($run->getId())['state']);
        self::assertSame([], self::runRows());
    }

    public function test_close_dryRun_writesNone(): void
    {
        $run = self::startRun(self::source(streams: 1, jobs: 1, items: 1), ['dry' => '1']);

        self::runAll($run->getId());

        self::assertSame(Run::DONE, self::stored($run->getId())['state']);
        self::assertSame([], self::runRows());
    }

    /** the log keeps most rows 40 days; the row of a run by hand is the lasting trace of it */
    public function test_logCleanup_keepsImportRun(): void
    {
        self::assertContains(Run::LOG_EVENT, ScheduleAaTasks::LOG_KEPT);
    }

    /** a run in error waits to go on; the next upload ends it, and its end writes the row */
    public function test_close_runInErrorEndedByTheNextUpload_writesItsRow(): void
    {
        $source         = self::source(streams: 1, jobs: 1, items: 1);
        $source->onJobs = static fn(Stream $stream, Context $ctx) => throw new SourceRefused('SOURCE', 'Not a file of the agency');
        $run            = $this->uploadRun($source);
        self::runAll($run->getId());
        self::assertSame([Run::ERROR, 'SOURCE'], self::errorOf($run->getId()));
        self::storedSet($run->getId(), 'counts', '{"new":3,"errors":1}');
        self::assertSame([], self::runRows(), 'not while it may go on');

        DB_AA::transaction(static fn() => TestRun::lockForUpdate($run->getId())?->end(AuthGetUid(), 'UPLOAD_START'));
        while (self::queue()) {
            self::runOne();
        }

        self::assertSame([['Import_' . self::DEF, 'Importrun:' . self::SLICE . ':custom#:scripted:upload:' . self::USER . ':3:0:0:0:1']], self::runRows());
    }

    /** log.params has 128 bytes: a long user name gives up its tail, the counts stay */
    public function test_close_longUser_rowFitsTheColumn(): void
    {
        $run = self::startRun(self::source(streams: 1, jobs: 1, items: 1), ['user' => 'uid=' . str_repeat('x', 150) . ',ou=People']);

        self::runAll($run->getId());

        $params = self::runRows()[0][1] ?? '';
        self::assertLessThanOrEqual(128, strlen($params));
        self::assertStringEndsWith(':1:0:0:0:0', $params);
    }

    /** @return list<array{string, string}> selector and params of the log rows of runs that ended */
    private static function runRows(): array
    {
        return array_values(array_map(
            static fn(array $r): array => [(string) $r['selector'], (string) $r['params']],
            array_filter(TableDb::rows('log'), static fn(array $r): bool => $r['type'] === Run::LOG_EVENT),
        ));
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
