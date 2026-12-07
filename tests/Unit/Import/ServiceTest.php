<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use AA\Import\Catalog;
use AA\Import\CatalogEntry;
use AA\Import\CatalogPage;
use AA\Import\ChangeResult;
use AA\Import\Context;
use AA\Import\Definition;
use AA\Import\Mapping;
use AA\Import\Registry;
use AA\Import\Run;
use AA\Import\RunCursor;
use AA\Import\Service;
use AA\Import\StartResult;
use AA\Import\StreamState;
use AA\IO\DB\DB_AA;
use AA\IO\ImportFile;
use AA\IO\SourceRefused;
use AA\IO\SourceUnavailable;
use AA\Later\BatchFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Central\Package\Fixtures\TableDb;
use Tests\Unit\Import\Fixtures\RunSteps;

require_once __DIR__ . '/fixtures/RunSteps.php';

/**
 * The one way to start, continue and end an import run and to change its source, settings and
 * mapping. Each test in its own process: FakeSlice loads include/locsess.php, whose getDB() collides
 * with the stub tests/Unit/IO/DB loads when that directory runs first; the source loads into the
 * global namespace.
 */
#[RunTestsInSeparateProcesses]
final class ServiceTest extends TestCase
{
    use RunSteps {
        setUp as private stepsSetUp;
        tearDown as private stepsTearDown;
    }

    private const SOURCE = 'custom:service';
    private const TASK   = '7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d7d';
    /** a long id that names no module - an item, say */
    private const ITEM = '8e8e8e8e8e8e8e8e8e8e8e8e8e8e8e8e';
    /** another import of SLICE */
    private const SIBLING = 'fedcba9876543210fedcba9876543210';
    /** a planned task of OTHER */
    private const OTHER_TASK = '9f9f9f9f9f9f9f9f9f9f9f9f9f9f9f9f';
    /** a site module */
    private const SITE = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
    /** a source fed by an uploaded file */
    private const UPLOAD_SOURCE = 'custom:file';
    /** the same, whose code must not run */
    private const THROWING_UPLOAD = 'custom:upload';
    /** a mapping of the key and the password of a reader from the column "Heslo" */
    private const PASSWORD_MAPPING = '{"rows":[{"to":"relation........","t":"copyfield","p":{"field2copy":"key"}},{"to":"password........","t":"copyfield","p":{"field2copy":"Heslo"}}]}';

    protected function setUp(): void
    {
        // a logged-in user: a planned start reads even his rights from the storage, which mirrors the session below
        $GLOBALS['auth'] = new class {
            public function getUid(): string
            {
                return 'uid-me';
            }
        };
        self::storedPerms([]);
        $this->stepsSetUp();
        $dir = __DIR__ . '/fixtures/service';
        Registry::setCustomRootForTests(dirname($dir), $dir);
        Registry::sources();   // the tests set the source's statics
        \ServiceSource::$streamKeys  = ['s1', 's2', 's3'];
        \ServiceSource::$refuse      = null;
        \ServiceSource::$failStreams = null;
        \ServiceSource::$onStreams   = null;
        \ServiceSource::$created     = [];
        \ServiceSource::$mapping     = null;
        \ServiceSource::$failProperties = null;
        \ServiceSource::$failMapping    = null;
        \ServiceSource::$unchangedWhenKnown = false;
        \ServiceSource::$jobCalls       = [];
        TableDb::$tables['module'] = [['id' => self::SLICE, 'type' => 'S'], ['id' => self::OTHER, 'type' => 'S'], ['id' => self::SITE, 'type' => 'W']];
        $row = 900000;   // above the ids the tests' own writes get
        foreach ([self::TASK => self::SLICE, self::OTHER_TASK => self::OTHER] as $task => $slice) {
            foreach (['aa_type' => 'AA_Plannedtask', 'aa_owner' => $slice] as $property => $value) {
                TableDb::$tables['object_text'][] = ['id' => ++$row, 'object_id' => $task, 'property' => $property, 'priority' => 0, 'value' => $value, 'flag' => null];
            }
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', self::storedFiles());
        Registry::setCustomRootForTests(null);
        $this->stepsTearDown();
        unset($GLOBALS['auth']);
    }

    // ------------------------------------------------------------ start()

    public function test_start_queuesRunWithSnapshotAndFrozenStreams(): void
    {
        $def = self::definition(['settings' => '{"territory":"cz"}']);
        // the page's copy is older than the stored definition - the run takes what is stored, under the lock
        $stale = clone $def;
        $stale->setProperty('mapping', '{"rows":[]}');
        self::storedPerms(['uid-9' => [self::SLICE => PS_FEEDING]]);
        TableDb::$log = [];

        $r = Service::start($stale, 'changed', ['streams' => ['s3', 's1']], 'plan:' . self::TASK, 'uid-9');

        $this->assertSame('queued', $r->code);
        $run = self::stored($r->runId);
        $this->assertSame(Run::class, $run['aa_type']);
        $this->assertSame(self::DEF, $run['subject']);
        $this->assertSame('running', $run['state']);
        $this->assertSame('uid-9', $run['user']);
        $this->assertSame('changed', $run['mode']);
        $this->assertSame('plan:' . self::TASK, $run['trigger']);
        $this->assertSame('', $run['dry']);
        $this->assertSame('', $run['limit']);
        $this->assertSame(RunCursor::START, json_decode($run['position'], true));
        $this->assertSame($def->snapshot(), json_decode($run['snapshot'], true));
        $this->assertSame(['s1', 's3'], json_decode($run['stream_keys'], true), 'in the order of the source');
        $this->assertSame('1', $run['streams_chosen']);
        $this->assertSame([['territory' => 'cz']], \ServiceSource::$created, 'the source of the stored settings');
        $this->assertTrue(self::lockedBeforeRun(self::DEF), 'decided under the lock of the definition');
        $queue = self::queue();
        $this->assertCount(1, $queue);
        $this->assertSame('Import_' . self::DEF, $queue[0]['selector']);
        $this->assertSame(5, (int) $queue[0]['priority']);

        \ServiceSource::$streamKeys = ['s1', 's2', 's1', 's3'];
        $all = Service::start(self::definition(['settings' => ''], self::SIBLING), 'run', [], 'manual', AuthGetUid());
        $this->assertSame(['s1', 's2', 's3'], json_decode(self::stored($all->runId)['stream_keys'], true), 'every stream when none is chosen, each once');
        $this->assertSame('', self::stored($all->runId)['streams_chosen'] ?? '', 'all the source has - none chosen');
    }

    public function test_start_manualStillBusyOnError(): void
    {
        $def   = self::definition();
        $first = Service::start($def, 'run', [], 'manual', AuthGetUid());

        foreach (['running', 'error'] as $state) {
            self::storedSet($first->runId, 'state', $state);
            // hanging too: no step for days
            self::storedSet($first->runId, 'started', '1000');
            self::storedSet($first->runId, 'next_at', '');

            $r = Service::start($def, 'run', [], 'manual', AuthGetUid());

            $this->assertSame(['busy', $first->runId, $state], [$r->code, $r->runId, $r->reason], $state);
            $this->assertSame($state, self::stored($first->runId)['state']);
        }
        $this->assertCount(1, self::runIds());
    }

    /** one outage of the source must not stop the planned imports for good */
    public function test_start_planEndsErroredRunAndStarts(): void
    {
        $def = self::definition();
        $old = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($old, 'state', 'error');

        $r = Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid());

        $this->assertSame('queued', $r->code);
        $this->assertSame('ended', self::stored($old)['state']);
        $this->assertSame([$old, $r->runId], self::runIds());
        $this->assertSame('running', self::stored($r->runId)['state']);
    }

    public function test_start_planEndsStuckRunAndStarts(): void
    {
        $def = self::definition();
        $old = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        // no step for days, none queued
        self::storedSet($old, 'started', '1000');
        self::storedSet($old, 'next_at', '');

        $r = Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid());

        $this->assertSame('queued', $r->code);
        $this->assertSame('ended', self::stored($old)['state']);
        $this->assertCount(2, self::runIds());
    }

    public function test_start_planBlockedByLiveRun(): void
    {
        $def = self::definition();
        $old = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;

        $this->assertSame(['busy', 'running'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())), 'queued, not hanging');

        // in error, but the step that failed may still be storing items
        self::storedSet($old, 'state', 'error');
        foreach ([time() + 60, time() - Run::DEAD_GRACE + 5] as $lease) {
            self::storedSet($old, 'lease', (string) $lease);
            self::storedSet($old, 'lease_tok', 'tok');

            $this->assertSame(['busy', 'error'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        }
        $this->assertSame([$old], self::runIds());
        $this->assertSame('error', self::stored($old)['state']);
    }

    public function test_start_endedRunNotedInNewReport(): void
    {
        $def = self::definition();
        $old = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($old, 'state', 'error');

        $new = Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())->runId;

        $this->assertSame([$old], json_decode(self::stored($new)['replaced'], true), 'the report of the new run names it');
        $this->assertSame('SCHEDULED_START', json_decode(self::stored($old)['progress'], true)['note']);
        $this->assertSame('', self::stored(Service::start(self::definition([], self::SIBLING), 'run', [], 'manual', AuthGetUid())->runId)['replaced'] ?? '');
    }

    /** the end and the start in one transaction: no new run, no end */
    public function test_start_planEndsOnlyWithTheStart(): void
    {
        $def = self::definition();
        $old = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($old, 'state', 'error');

        \ServiceSource::$failStreams = new SourceRefused('AUTH', 'the source refuses');
        $this->assertSame('invalid', Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())->code);
        $this->assertSame('error', self::stored($old)['state'], 'a start refused ends nothing');

        \ServiceSource::$failStreams = null;
        TableDb::$commitFails         = true;
        try {
            Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid());
            $this->fail('the commit fails');
        } catch (\RuntimeException) {
        } finally {
            TableDb::$commitFails = false;
        }
        $this->assertSame('error', self::stored($old)['state']);
        $this->assertSame([$old], self::runIds());
    }

    public function test_start_planOfAUserWhoMayNotEndItRefused(): void
    {
        $def = self::definition();
        $old = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($old, 'state', 'error');
        // whoever set the plan has lost the right to run the imports of the slice
        self::perms(PS_EDIT_ALL_ITEMS, PS_FEEDING);

        $this->assertSame(['invalid', 'FORBIDDEN'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame('error', self::stored($old)['state']);
        $this->assertSame([$old], self::runIds());
    }

    /** a planned start runs with the right of whoever saved the task - read as it is now, not from the
     *  permissions the session of the queue's request keeps for its own user */
    public function test_start_planChecksFeedingOfTaskAuthor(): void
    {
        $def = self::definition();
        self::storedPerms(['uid-author' => [self::SLICE => PS_FORMS . PS_EDIT_ALL_ITEMS, self::OTHER => PS_FEEDING]]);

        $this->assertSame(['invalid', 'FORBIDDEN'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, 'uid-author')));
        $this->assertSame([], self::runIds());
        $this->assertSame(AuthGetUid(), $GLOBALS['permission_uid'], 'the session keeps its own permissions');

        // the role of an administrator holds the feeding
        self::storedPerms(['uid-author' => [self::SLICE => \AA_Perm::ROLES['ADMINISTRATOR']['id']]]);
        $this->assertSame('queued', Service::start($def, 'run', [], 'plan:' . self::TASK, 'uid-author')->code);
    }

    /** the session keeps the rights the user had when he logged in - a plan asks the storage */
    public function test_start_planReadsRightsOfTheLoggedInUserFresh(): void
    {
        $def = self::definition();
        self::storedPerms(['uid-me' => [self::SLICE => PS_EDIT_ALL_ITEMS]]);

        $this->assertSame(['invalid', 'FORBIDDEN'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame('queued', Service::start($def, 'run', [], 'manual', AuthGetUid())->code, 'a page reads the session');
    }

    /** a plan runs every few minutes - its refusal is logged once a day */
    public function test_plannedStart_refusalLoggedOnceADay(): void
    {
        $def = self::definition(['enabled' => '1', 'mapping' => '{"rows":[{"to":"text...........9","t":"copyfield","p":{"field2copy":"key"}}]}', 'key_fields' => '["text...........9"]']);

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
            \AA\Util\LogOnce::reset();   // as the next queue round, in another request
        }
        $this->assertSame(['#' . self::DEF . ' DEFINITION'], self::logged());
    }

    /** a planned start has no page to show why it was refused - State Check reads it from the log */
    public function test_plannedStart_refusalLogged(): void
    {
        $def = self::definition(['mapping' => '{"rows":[{"to":"text...........9","t":"copyfield","p":{"field2copy":"key"}}]}', 'key_fields' => '["text...........9"]']);

        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::logged(), 'the page shows a manual refusal');

        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame(['#' . self::DEF . ' DEFINITION'], self::logged());

        // a bug of the source is logged once, by its class and line
        self::storedSet(self::DEF, 'mapping', self::NO_PARAM_MAPPING);
        self::storedSet(self::DEF, 'key_fields', '["relation........"]');
        \ServiceSource::$failStreams = new \RuntimeException('a bug');
        $this->assertSame(['invalid', 'SOURCE'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertCount(2, self::logged());
        $this->assertStringContainsString('RuntimeException', self::logged()[1]);
    }

    /** @return array<string, array{array<string, string>, string}> what another process writes into the run meanwhile, the reason */
    public static function takenMeanwhile(): array
    {
        return [
            'a step claimed it'      => [['lease' => '+60', 'lease_tok' => 'tok'], 'error'],
            'a Continue went through' => [['state' => 'running', 'next_at' => '+0'], 'running'],
            'ended, its step working' => [['state' => 'ended', 'lease' => '+60', 'lease_tok' => 'tok'], 'LEASE'],
        ];
    }

    /** @param array<string, string> $write */
    #[DataProvider('takenMeanwhile')]
    public function test_start_planDecidesAgainUnderTheLock(array $write, string $reason): void
    {
        $def = self::definition();
        $old = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($old, 'state', 'error');
        $written = [];
        \ServiceSource::$onStreams = static function () use ($old, $write, &$written): void {
            foreach ($write as $property => $value) {
                self::storedSet($old, $property, str_starts_with($value, '+') ? (string) (time() + (int) $value) : $value);
            }
            $written = self::stored($old);
        };

        $this->assertSame(['busy', $reason], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame($written, self::stored($old), 'left as the other process wrote it');
        $this->assertSame([$old], self::runIds());
    }

    public function test_start_planRunEndedMeanwhileNotNamed(): void
    {
        $def = self::definition();
        $old = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($old, 'state', 'error');
        \ServiceSource::$onStreams = static fn() => self::storedSet($old, 'state', 'ended');

        $r = Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid());

        $this->assertSame('queued', $r->code);
        $this->assertSame('', self::stored($r->runId)['replaced'] ?? '', 'the planned start did not end it');
        $this->assertArrayNotHasKey('note', (array) json_decode(self::stored($old)['progress'] ?? '', true));
    }

    /** every run is decided before the first one is ended: a refusal leaves all of them as they were */
    public function test_start_planEndsNoneWhenOneRefuses(): void
    {
        $def  = self::definition();
        $runs = [Service::start($def, 'run', [], 'manual', AuthGetUid())->runId, self::importRun()];
        foreach ([0, 1] as $refusing) {
            foreach ($runs as $id) {
                self::storedSet($id, 'state', 'error');
                self::storedSet($id, 'lease', '');
                self::storedSet($id, 'lease_tok', '');
            }
            \ServiceSource::$onStreams = static function () use ($runs, $refusing): void {
                self::storedSet($runs[$refusing], 'lease', (string) (time() + 60));
                self::storedSet($runs[$refusing], 'lease_tok', 'tok');
            };

            $this->assertSame(['busy', 'error'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())), "run $refusing refuses");
            $this->assertSame(['error', 'error'], array_map(static fn(string $id): string => self::stored($id)['state'], $runs), "run $refusing refuses");
        }
        $this->assertCount(2, self::runIds());
    }

    /** a double click, or a plan and a click at once - one run, the second is busy */
    public function test_start_doubleClickOneRun(): void
    {
        $def = self::definition();

        $one = Service::start($def, 'run', [], 'manual', AuthGetUid());
        TableDb::$log = [];
        $two = Service::start($def, 'run', [], 'manual', AuthGetUid());

        $lock = self::firstIndex(static fn(string $sql): bool => str_contains($sql, self::DEF) && str_ends_with($sql, ' FOR UPDATE'));
        $runs = array_keys(array_filter(TableDb::$log, static fn(string $sql): bool => str_contains($sql, "'subject'")));
        $this->assertNotNull($lock);
        $this->assertGreaterThan($lock, max($runs), 'the runs are looked up under the lock of the definition');

        $this->assertSame('queued', $one->code);
        $this->assertSame(['busy', $one->runId, 'running'], [$two->code, $two->runId, $two->reason]);
        $this->assertSame([$one->runId], self::runIds());
        $this->assertCount(1, self::queue());
    }

    public function test_start_busyWhileEndedRunHoldsLease(): void
    {
        $def   = self::definition();
        $ended = Service::start($def, 'run', [], 'manual', AuthGetUid());
        Service::end($ended->runId, AuthGetUid());
        // a step claimed before the end may still store items with the old snapshot
        self::storedSet($ended->runId, 'lease', (string) (time() + 60));
        self::storedSet($ended->runId, 'lease_tok', 'tok');

        $r = Service::start($def, 'run', [], 'manual', AuthGetUid());

        $this->assertSame(['busy', $ended->runId, 'LEASE'], [$r->code, $r->runId, $r->reason]);

        self::storedSet($ended->runId, 'lease', (string) (time() - 1));
        $this->assertSame('queued', Service::start($def, 'run', [], 'manual', AuthGetUid())->code, 'once the lease is out');
    }

    public function test_start_noInnodb(): void
    {
        $def = self::definition();
        TableDb::$engines['object_text'] = 'MyISAM';
        $before = TableDb::$tables;

        $r = Service::start($def, 'run', [], 'manual', AuthGetUid());

        $this->assertSame(['invalid', 'NO_TRANSACTION'], [$r->code, $r->reason]);
        $this->assertSame($before, TableDb::$tables);
    }

    /** a target field deleted from the slice after the definition was saved */
    public function test_start_invalidMapping(): void
    {
        $def = self::definition(['mapping' => '{"rows":[{"to":"text...........9","t":"copyfield","p":{"field2copy":"key"}}]}', 'key_fields' => '["text...........9"]']);

        $r = Service::start($def, 'run', [], 'manual', AuthGetUid());

        $this->assertSame(['invalid', 'DEFINITION'], [$r->code, $r->reason]);
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::queue());

        self::storedSet(self::DEF, 'mapping', '{not json');
        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));

        self::storedSet(self::DEF, 'mapping', self::NO_PARAM_MAPPING);
        self::storedSet(self::DEF, 'after_stream', "{x:\xff}");   // no JSON for the snapshot
        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
    }

    /** the run reads where its key looks at its first step - a mask it cannot read would fail it there */
    public function test_start_unreadableKeyBins_isRefused(): void
    {
        $def = self::definition(['key_bins' => 'all']);

        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());

        foreach (['', (string) AA_BIN_ACTIVE] as $bins) {
            self::storedSet(self::DEF, 'key_bins', $bins);
            $r = Service::start($def, 'run', [], 'manual', AuthGetUid());
            $this->assertSame('queued', $r->code, "key_bins '$bins'");
            Service::end((string) $r->runId, AuthGetUid());
        }
    }

    public function test_start_unknownSource(): void
    {
        $def = self::definition(['source' => 'custom:gone']);

        $this->assertSame(['invalid', 'NO_SOURCE'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
    }

    public function test_start_sourceFailing(): void
    {
        $def = self::definition();
        \ServiceSource::$failStreams = new SourceUnavailable('TRANSPORT', 'down at token=s3cr3t');
        $this->assertSame(['invalid', 'TRANSPORT'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));

        \ServiceSource::$failStreams = new \RuntimeException('a bug of the source at token=s3cr3t');
        $this->assertSame(['invalid', 'SOURCE'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));

        \ServiceSource::$failStreams = null;
        \ServiceSource::$refuse      = new SourceRefused('NO_CREDENTIAL');
        $this->assertSame(['invalid', 'NO_CREDENTIAL'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        // the page shows a refusal; only the bug of the source is logged - by class and line
        $this->assertSame(['RuntimeException'], array_map(static fn(string $p): string => explode(' ', $p)[1], self::logged()));

        // a planned start has no page: its refusal is logged too, by its code - once a day for the import
        TableDb::$tables['log'] = [];
        $this->assertSame(['invalid', 'NO_CREDENTIAL'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame(['#' . self::DEF . ' NO_CREDENTIAL'], self::logged());
        $this->assertSame([], self::runIds());
        $this->assertStringNotContainsString('s3cr3t', json_encode(TableDb::$tables, JSON_THROW_ON_ERROR));
    }

    public function test_start_disabledFromPlanIsOff(): void
    {
        $def = self::definition(['enabled' => '']);

        $this->assertSame('off', Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())->code);
        $this->assertSame([], self::runIds());
    }

    /** the trigger is not taken on its word: a task of the slice, and no task events yet */
    public function test_start_triggerOfAnotherTaskRefused(): void
    {
        $def = self::definition();

        // another task, no object, an object of the slice that is no task, a task run on an event
        foreach (['plan:' . self::OTHER_TASK, 'plan:' . self::ITEM, 'plan:' . self::DEF, 'event:' . self::TASK] as $trigger) {
            $this->assertSame(['invalid', 'TRIGGER'], self::codeOf(Service::start($def, 'run', [], $trigger, AuthGetUid())), $trigger);
        }
        $this->assertSame([], self::runIds());
        $this->assertSame('queued', Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())->code);
    }

    public function test_start_badTriggerThrows(): void
    {
        $def = self::definition();

        $this->expectException(\InvalidArgumentException::class);
        Service::start($def, 'run', [], 'plan:' . strtoupper(self::TASK), AuthGetUid());
    }

    /** a run fed by a file starts only through startUpload(), which takes the file */
    public function test_start_uploadTrigger_isNotAccepted(): void
    {
        $def = self::definition();

        $this->expectException(\InvalidArgumentException::class);
        Service::start($def, 'run', [], 'upload', AuthGetUid());
    }

    /** a feeder of SLICE may not read OTHER through a setting another user stored; the plan keeps that user's grant */
    public function test_start_manualRechecksSliceSettings(): void
    {
        $def = self::definition(['settings' => '{"slice":"' . self::OTHER . '"}']);
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);

        $this->assertSame(['invalid', 'SLICE'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
        $this->assertSame('The setting "Slice of definitions" names a slice whose feeding you do not manage.', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame('queued', Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())->code);
    }

    // ------------------------------------------------------------ startUpload()

    /** the editors of a slice run its file imports; managing them stays the feeding right's */
    public function test_startUpload_editorWithoutFeedingRight_queues(): void
    {
        $def = self::uploadDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        TableDb::$tables['log'] = [];

        $r = self::upload($def);

        $this->assertSame('queued', $r->code);
        $run = self::stored($r->runId);
        $this->assertSame([Run::UPLOAD, 'run', 'running', ''], [$run['trigger'], $run['mode'], $run['state'], $run['dry'] ?? '']);
        $this->assertSame([ImportFile::dirOf(self::SLICE) . '/' . $run['upload']], self::storedFiles(), 'stored under the name the run carries');
        $this->assertSame('a;b', ImportFile::read(ImportFile::dirOf(self::SLICE), $run['upload']));
        $this->assertSame(['file'], json_decode($run['stream_keys'], true));
        $this->assertTrue(Run::get($r->runId)?->mayControl(AuthGetUid()), 'he sees and controls the run');
        $this->assertSame([], self::logged());
    }

    public function test_startUpload_readerOnly_isForbidden(): void
    {
        $def = self::uploadDefinition();
        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS . PS_FEEDING);

        $this->assertSame(['invalid', 'FORBIDDEN'], self::codeOf(Service::startUpload($def, self::file(), AuthGetUid())));
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::storedFiles());
    }

    public function test_startUpload_sourceNotUploadable_isRefused(): void
    {
        $def = self::definition();

        $this->assertSame(['invalid', 'NOT_UPLOADABLE'], self::codeOf(Service::startUpload($def, self::file(), AuthGetUid())));
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::storedFiles());
        $this->assertSame([], \ServiceSource::$created, 'no code of the source ran');
    }

    public function test_startUpload_badFile_isRefused(): void
    {
        $def = self::uploadDefinition();

        foreach ([self::file(['error' => UPLOAD_ERR_PARTIAL]), self::file(['size' => \FileSource::$maxBytes + 1]), self::file(['size' => 0])] as $file) {
            $this->assertSame(['invalid', 'UPLOAD'], self::codeOf(Service::startUpload($def, $file, AuthGetUid())));
        }
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::storedFiles());
    }

    /** only a file PHP received in the request is taken: a forged tmp_name copies no file of the server */
    public function test_startUpload_fileNotUploaded_isRefused(): void
    {
        $def = self::uploadDefinition();
        \FileSource::$maxBytes = 1000000;
        $GLOBALS['mgettext_lang'] = 'en-utf8';   // Files names the file in the charset of the language

        $this->assertSame(['invalid', 'UPLOAD'], self::codeOf(Service::startUpload($def, self::file(['tmp_name' => __FILE__, 'size' => 100]), AuthGetUid())));
        $this->assertSame([], self::storedFiles());
        $this->assertSame([], self::runIds());
    }

    /** pasted text is the other form of the file: stored the same way, the run reads it */
    public function test_startUpload_text_runsLikeAFile(): void
    {
        $def = self::uploadDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $GLOBALS['mgettext_lang'] = 'en-utf8';   // Files names the file in the charset of the language

        $r = Service::startUpload($def, self::file(['error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'tmp_name' => '']), AuthGetUid(), "a;b\n1;2");

        $this->assertSame('queued', $r->code);
        $run = self::stored($r->runId);
        $this->assertSame([Run::UPLOAD, 'running'], [$run['trigger'], $run['state']]);
        $this->assertSame([ImportFile::dirOf(self::SLICE) . '/' . $run['upload']], self::storedFiles());
        $this->assertSame("a;b\n1;2", ImportFile::read(ImportFile::dirOf(self::SLICE), $run['upload']));

        $this->assertSame(['invalid', 'UPLOAD'], self::codeOf(Service::startUpload($def, [], AuthGetUid(), str_repeat('x', \FileSource::$maxBytes + 1))), 'the cap of the file');
        $this->assertCount(1, self::storedFiles());
    }

    /** one or the other - the page does not guess which the user meant */
    public function test_startUpload_fileAndText_isRefused(): void
    {
        $def = self::uploadDefinition();
        $GLOBALS['mgettext_lang'] = 'en-utf8';

        $this->assertSame(['invalid', 'UPLOAD'], self::codeOf(Service::startUpload($def, self::file(), AuthGetUid(), 'a;b')));
        $this->assertSame(['invalid', 'UPLOAD'], self::codeOf(Service::startUpload($def, self::file(['error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]), AuthGetUid(), 'a;b')), 'a file too large for PHP is still a file');
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::storedFiles());
    }

    /** the refusal says which: both sent, or too large - with the most the import takes, PHP's limits counted */
    public function test_startUpload_refusal_saysBothOrTheLimit(): void
    {
        $def = self::uploadDefinition();
        $GLOBALS['mgettext_lang'] = 'en-utf8';
        $max = (string) Service::uploadLimit($def);
        $this->assertSame((string) \FileSource::$maxBytes, $max, 'the source takes less than PHP');

        $detail = static fn(StartResult $r): array => [$r->reason, $r->detail];
        $this->assertSame(['UPLOAD', 'both'], $detail(Service::startUpload($def, self::file(), AuthGetUid(), 'a;b')));
        $this->assertSame(['UPLOAD', "max:$max"], $detail(Service::startUpload($def, self::file(['size' => \FileSource::$maxBytes + 1]), AuthGetUid())), 'a file');
        $this->assertSame(['UPLOAD', "max:$max"], $detail(Service::startUpload($def, self::file(['error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]), AuthGetUid())), 'a file PHP did not take');
        $this->assertSame(['UPLOAD', "max:$max"], $detail(Service::startUpload($def, [], AuthGetUid(), str_repeat('x', \FileSource::$maxBytes + 1))), 'a text');
        $this->assertSame(['UPLOAD', ''], $detail(Service::startUpload($def, self::file(['error' => UPLOAD_ERR_PARTIAL]), AuthGetUid())), 'broken on the way');
        $this->assertSame(['UPLOAD', ''], $detail(Service::startUpload($def, [], AuthGetUid(), ' ')), 'nothing');
        $this->assertSame(['UPLOAD', "max:$max"], [Service::stageUpload($def, [], AuthGetUid(), str_repeat('x', \FileSource::$maxBytes + 1))->code, Service::stageUpload($def, [], AuthGetUid(), str_repeat('x', \FileSource::$maxBytes + 1))->detail], 'staged');
        $this->assertSame([], self::storedFiles());
    }

    /** PHP's limit of an uploaded file binds a file only; pasted text is bound by that of the form body */
    public function test_startUpload_limitOfPhp_fileOrText(): void
    {
        $def = self::uploadDefinition();
        $GLOBALS['mgettext_lang'] = 'en-utf8';
        \FileSource::$maxBytes = PHP_INT_MAX;
        [$file, $body] = [ini_parse_quantity((string) ini_get('upload_max_filesize')), ini_parse_quantity((string) ini_get('post_max_size'))];
        if (($file <= 0) || ($body <= 0) || ($file >= $body)) {
            $this->markTestSkipped('needs upload_max_filesize below post_max_size');
        }

        $this->assertSame("max:$file", Service::startUpload($def, self::file(['error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]), AuthGetUid())->detail);
        $this->assertSame($file, Service::uploadLimit($def), 'a body PHP dropped: the page cannot tell a file from text, so the lower');

        \FileSource::$maxBytes = $file + 10;
        $this->assertSame('max:' . ($file + 10), Service::startUpload($def, [], AuthGetUid(), str_repeat('x', $file + 11))->detail, 'text over the limit of a file is no file');
    }

    public function test_startUpload_neither_isRefused(): void
    {
        $def = self::uploadDefinition();
        $GLOBALS['mgettext_lang'] = 'en-utf8';

        foreach (['nothing' => [[], ''], 'no file chosen' => [self::file(['error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'tmp_name' => '']), ''], 'white space' => [[], " \n"]] as $case => [$file, $text]) {
            $this->assertSame(['invalid', 'UPLOAD'], self::codeOf(Service::startUpload($def, $file, AuthGetUid(), $text)), $case);
        }
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::storedFiles());
    }

    /** the file is stored before the start decides; a refusal, or a start that throws, takes it away */
    public function test_startUpload_refusal_deletesTheStoredFile(): void
    {
        $def = self::uploadDefinition(['mapping' => '{"rows":[{"to":"text...........9","t":"copyfield","p":{"field2copy":"key"}}]}', 'key_fields' => '["text...........9"]']);

        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(self::upload($def)));
        $this->assertSame([], self::storedFiles());

        self::storedSet(self::DEF, 'mapping', self::NO_PARAM_MAPPING);
        self::storedSet(self::DEF, 'key_fields', '["relation........"]');
        TableDb::$commitFails = true;
        try {
            self::upload($def);
            $this->fail('the commit fails');
        } catch (\RuntimeException) {
        } finally {
            TableDb::$commitFails = false;
        }
        $this->assertSame([], self::storedFiles());
        $this->assertSame([], self::runIds());
    }

    /** the switch is for the plan */
    public function test_startUpload_disabledDefinition_queues(): void
    {
        $def = self::uploadDefinition(['enabled' => '']);

        $this->assertSame('queued', self::upload($def)->code);
    }

    /** a run in error waits for nobody: the next file replaces it, as a planned start does */
    public function test_startUpload_runInError_isReplaced(): void
    {
        $def = self::uploadDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $old = self::upload($def)->runId;
        self::storedSet($old, 'state', Run::ERROR);

        $r = self::upload($def);

        $this->assertSame('queued', $r->code);
        $this->assertSame([Run::ENDED, Run::RUNNING], [self::stored($old)['state'], self::stored($r->runId)['state']]);
        $this->assertSame([$old], json_decode(self::stored($r->runId)['replaced'], true));
        $this->assertCount(2, self::storedFiles(), 'the old file goes when its run closes');
    }

    public function test_startUpload_replacedRun_endsWithTheUploadNote(): void
    {
        $def = self::uploadDefinition();
        $old = self::upload($def)->runId;
        self::storedSet($old, 'state', Run::ERROR);

        self::upload($def);

        $this->assertSame('UPLOAD_START', json_decode(self::stored($old)['progress'], true)['note']);
    }

    /** a step may be storing items: both runs would store them */
    public function test_startUpload_workingRun_isBusy(): void
    {
        $def   = self::uploadDefinition();
        $first = self::upload($def)->runId;

        $r = self::upload($def);

        $this->assertSame(['busy', $first, Run::RUNNING], [$r->code, $r->runId, $r->reason]);
        $this->assertSame([$first], self::runIds());
        $this->assertSame([ImportFile::dirOf(self::SLICE) . '/' . self::stored($first)['upload']], self::storedFiles(), 'only the file of the working run stays');
    }

    /** whoever uploaded the file goes on with its run, or ends it */
    public function test_startUpload_editorContinuesAndEndsTheRun(): void
    {
        $def = self::uploadDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $run = self::upload($def)->runId;
        self::storedSet($run, 'state', Run::ERROR);

        $this->assertSame('queued', Service::resume($run, AuthGetUid())->code);
        Service::end($run, AuthGetUid());
        $this->assertSame(Run::ENDED, self::stored($run)['state']);
    }

    /** the settings were chosen by whoever manages the import - an editor goes on with the run all the same */
    public function test_resume_uploadRun_leavesTheSettingsUnchecked(): void
    {
        $def = self::uploadDefinition(['settings' => '{"slice":"' . self::OTHER . '"}']);
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $run = self::upload($def)->runId;
        self::storedSet($run, 'state', Run::ERROR);
        Service::hurryQueue();

        $this->assertSame('queued', Service::resume($run, AuthGetUid())->code);
        $this->assertFalse(Service::hurryQueue(), 'its steps are the page\'s, in the rights of whoever uploaded - the queue is not hurried to them');
    }

    /** the source changed between the first look and the locked one */
    public function test_startStored_sourceChangedBeforeTheLock_isRefused(): void
    {
        $def = self::uploadDefinition();
        self::onDefinitionLock(static fn() => self::storedSet(self::DEF, 'source', self::SOURCE));

        $this->assertSame(['invalid', 'NOT_UPLOADABLE'], self::codeOf(self::upload($def)));
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::storedFiles());
    }

    public function test_start_sourceTurnedUploadableBeforeTheLock_needsAFile(): void
    {
        $def = self::uploadDefinition(['source' => self::SOURCE]);
        self::onDefinitionLock(static fn() => self::storedSet(self::DEF, 'source', self::UPLOAD_SOURCE));

        $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
    }

    /** Run in the Manager, the buttons of the detail, {import} - none has a file */
    public function test_start_manualOfAnUploadableSource_needsAFile(): void
    {
        $def = self::uploadDefinition(['source' => self::THROWING_UPLOAD]);

        $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::start($def, 'check', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
    }

    public function test_start_plannedOfAnUploadableSource_needsAFile(): void
    {
        $def = self::uploadDefinition(['source' => self::THROWING_UPLOAD]);

        $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame([], self::runIds());
    }

    /** decided before the runs in the way: a planned start would end the run in error, and its file with it */
    public function test_start_plannedOfAnUploadableSource_leavesTheErroredUploadRunAndItsFile(): void
    {
        $def = self::uploadDefinition();
        $old = self::upload($def)->runId;
        self::storedSet($old, 'state', Run::ERROR);
        // no step for days: hanging too
        self::storedSet($old, 'started', '1000');

        $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame(Run::ERROR, self::stored($old)['state']);
        $this->assertCount(1, self::storedFiles());
    }

    // ------------------------------------------------------------ stageUpload(), startStaged()

    /** the file waits in the definition; the check reads a copy, so its end leaves the file waiting */
    public function test_stageUpload_storesTheFileAndChecksACopy(): void
    {
        $def = self::uploadDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        Service::hurryQueue();

        $r = self::stage($def, "a;b\n1;2");

        $this->assertSame(['CHANGED', ''], [$r->code, $r->detail]);
        $staged = self::stored(self::DEF)['upload'] ?? '';
        $this->assertSame("a;b\n1;2", ImportFile::read(ImportFile::dirOf(self::SLICE), $staged));
        $run = self::stored($r->runId);
        $this->assertSame([Run::UPLOAD, 'check', 'running'], [$run['trigger'], $run['mode'], $run['state']]);
        $this->assertNotSame($staged, $run['upload'], 'the check reads a copy');
        $this->assertSame("a;b\n1;2", ImportFile::read(ImportFile::dirOf(self::SLICE), $run['upload']));
        $this->assertCount(2, self::storedFiles());
        $this->assertFalse(Service::hurryQueue(), 'its steps are the page\'s, in the rights of whoever uploaded');
        $this->assertArrayNotHasKey('upload', $def->snapshot(), 'no run works with the waiting file');
        $this->assertNotContains('upload', Definition::MAPPING_PROPS);
    }

    /** a new file replaces the waiting one, which goes; the check of the old one reads what is gone - it
     *  ends, and the new file is checked, so the mapping gets its columns */
    public function test_stageUpload_replacesAndDeletesTheOld(): void
    {
        $def   = self::uploadDefinition();
        $first = self::stage($def, "a;b\n1;2");
        $old   = self::stored(self::DEF)['upload'];

        $r = self::stage($def, "c;d\n3;4");

        $this->assertSame(['CHANGED', ''], [$r->code, $r->detail]);
        $new = self::stored(self::DEF)['upload'];
        $this->assertNotSame($old, $new);
        $this->assertNull(ImportFile::path(ImportFile::dirOf(self::SLICE), $old));
        $this->assertSame("c;d\n3;4", ImportFile::read(ImportFile::dirOf(self::SLICE), $new));
        $this->assertSame([Run::ENDED, 'UPLOAD_START'], [self::stored($first->runId)['state'], json_decode(self::stored($first->runId)['progress'], true)['note'] ?? '']);
        $check = self::stored($r->runId);
        $this->assertSame(['check', Run::RUNNING], [$check['mode'], $check['state']]);
        $this->assertSame("c;d\n3;4", ImportFile::read(ImportFile::dirOf(self::SLICE), $check['upload']));
    }

    /** a dry run of the waiting file goes the same way; an import of it does not - it took the file over */
    public function test_stageUpload_endsTheDryRunOfTheOldButNoImport(): void
    {
        $def = self::uploadDefinition();
        self::staged($def);
        $dry = Service::startStaged($def, true, AuthGetUid());
        $this->assertSame('queued', $dry->code);

        $check = self::stage($def, "c;d\n3;4");
        $this->assertSame('', $check->detail);
        $this->assertSame(Run::ENDED, self::stored($dry->runId)['state']);
        self::finish($check->runId);

        $import = Service::startStaged($def, false, AuthGetUid());
        $this->assertSame('queued', $import->code);
        $r = self::stage($def, "e;f\n5;6");
        $this->assertSame(['CHANGED', 'NO_CHECK'], [$r->code, $r->detail]);
        $this->assertSame(Run::RUNNING, self::stored($import->runId)['state']);
    }

    /** a step of the old check working right now is not cut off: the new file waits unchecked */
    public function test_stageUpload_oldCheckWorking_newOneNotChecked(): void
    {
        $def   = self::uploadDefinition();
        $first = self::stage($def, "a;b\n1;2");
        self::leased($first->runId);

        $r = self::stage($def, "c;d\n3;4");

        $this->assertSame(['CHANGED', 'NO_CHECK'], [$r->code, $r->detail]);
        $this->assertSame(Run::RUNNING, self::stored($first->runId)['state']);
    }

    public function test_stageUpload_whoMayNotUpload_isForbidden(): void
    {
        $def = self::uploadDefinition();
        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS . PS_FEEDING);

        $this->assertSame('FORBIDDEN', self::stage($def, "a;b\n1;2")->code);
        $this->assertSame('', self::stored(self::DEF)['upload'] ?? '');
        $this->assertSame([], self::storedFiles());
        $this->assertSame([], self::runIds());
    }

    /** the same rules as for a run of an uploaded file: one of a file and text, a source that takes a file */
    public function test_stageUpload_badInput_isRefused(): void
    {
        $def = self::uploadDefinition();
        $GLOBALS['mgettext_lang'] = 'en-utf8';

        $this->assertSame('UPLOAD', Service::stageUpload($def, self::file(), AuthGetUid(), 'a;b')->code, 'both');
        $this->assertSame('UPLOAD', Service::stageUpload($def, [], AuthGetUid(), ' ')->code, 'neither');
        $this->assertSame('UPLOAD', Service::stageUpload($def, [], AuthGetUid(), str_repeat('x', \FileSource::$maxBytes + 1))->code, 'too large');
        $this->assertSame('NOT_UPLOADABLE', self::stage(self::definition(id: self::SIBLING), 'a;b')->code);
        $this->assertSame([], self::storedFiles());
        $this->assertSame([], self::runIds());
    }

    /** what runs in error or deleted imports left a week ago goes, as with every upload */
    public function test_stageUpload_deletesWeekOldFiles(): void
    {
        $def   = self::uploadDefinition();
        $dir   = ImportFile::dirOf(self::SLICE);
        $old   = ImportFile::PREFIX . '_' . str_repeat('ab', 16) . '_' . date('mdY', time() - 8 * 86400);
        $fresh = ImportFile::PREFIX . '_' . str_repeat('cd', 16) . '_' . date('mdY', time() - 6 * 86400);
        file_put_contents("$dir/$old", 'x');
        file_put_contents("$dir/$fresh", 'x');

        self::stage($def, 'a;b');

        $this->assertFileDoesNotExist("$dir/$old");
        $this->assertFileExists("$dir/$fresh");
    }

    public function test_startOrRefuse_uploadCheck_isAccepted(): void
    {
        $def = self::uploadDefinition();

        $r = self::upload($def, 'check');

        $this->assertSame('queued', $r->code);
        $this->assertSame([Run::UPLOAD, 'check', ''], [self::stored($r->runId)['trigger'], self::stored($r->runId)['mode'], self::stored($r->runId)['dry'] ?? '']);
    }

    public function test_startOrRefuse_uploadDry_isAccepted(): void
    {
        $def = self::uploadDefinition();

        $r = self::upload($def, 'run', ['dry' => true]);

        $this->assertSame('queued', $r->code);
        $run = self::stored($r->runId);
        $this->assertSame([Run::UPLOAD, 'run', '1', (string) Service::DRY_LIMIT], [$run['trigger'], $run['mode'], $run['dry'], $run['limit']]);
    }

    public function test_startOrRefuse_uploadOtherOptions_areRefused(): void
    {
        $def = self::uploadDefinition();

        foreach ([['run', ['limit' => 5]], ['run', ['dry' => false]], ['run', ['streams' => ['file']]], ['run', ['dry' => true, 'limit' => 5]], ['check', ['dry' => true]]] as [$mode, $opt]) {
            $this->assertSame(['invalid', 'OPTIONS'], self::codeOf(self::upload($def, $mode, $opt)), json_encode([$mode, $opt], JSON_THROW_ON_ERROR));
        }
        foreach (['changed', 'baseline'] as $mode) {
            $this->assertSame(['invalid', 'MODE'], self::codeOf(self::upload($def, $mode)), $mode);
        }
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::storedFiles());
    }

    public function test_startStaged_dry_takesACopyAndKeepsTheFile(): void
    {
        $def    = self::uploadDefinition();
        $staged = self::staged($def);
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $r = Service::startStaged($def, true, AuthGetUid());

        $this->assertSame('queued', $r->code);
        $run = self::stored($r->runId);
        $this->assertSame([Run::UPLOAD, 'run', '1'], [$run['trigger'], $run['mode'], $run['dry']]);
        $this->assertNotSame($staged, $run['upload']);
        $this->assertSame('a;b', ImportFile::read(ImportFile::dirOf(self::SLICE), $run['upload']));
        $this->assertSame($staged, self::stored(self::DEF)['upload']);
        $this->assertFalse(Service::hurryQueue(), 'the page steps it');
    }

    /** a check or a dry run deletes its copy when it ends, as any run its file */
    public function test_check_closed_deletesTheCopyNotTheStagedFile(): void
    {
        $def    = self::uploadDefinition();
        $r      = self::stage($def, 'a;b');
        $copy   = self::stored($r->runId)['upload'];
        $staged = self::stored(self::DEF)['upload'];

        self::finish($r->runId);

        $this->assertSame(Run::DONE, self::stored($r->runId)['state']);
        $this->assertNull(ImportFile::path(ImportFile::dirOf(self::SLICE), $copy));
        $this->assertSame('a;b', ImportFile::read(ImportFile::dirOf(self::SLICE), $staged));
    }

    /** the run carries the waiting file and deletes it at its end; the definition has none waiting then */
    public function test_startStaged_run_takesTheFileOver(): void
    {
        $def    = self::uploadDefinition();
        $staged = self::staged($def);

        $r = Service::startStaged($def, false, AuthGetUid());

        $this->assertSame('queued', $r->code);
        $this->assertSame([Run::UPLOAD, 'run', '', $staged], [self::stored($r->runId)['trigger'], self::stored($r->runId)['mode'], self::stored($r->runId)['dry'] ?? '', self::stored($r->runId)['upload']]);
        $this->assertSame('', self::stored(self::DEF)['upload'] ?? '');
        $this->assertTrue(self::lockedBeforeRun(self::DEF), 'taken over under the lock of the definition');
        $this->assertFalse(Service::hurryQueue());
        self::finish($r->runId);
        $this->assertSame([], self::storedFiles());
        $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::startStaged($def, false, AuthGetUid())), 'taken once');
    }

    public function test_startStaged_busy_keepsTheFile(): void
    {
        $def    = self::uploadDefinition();
        $check  = self::stage($def, 'a;b')->runId;
        $staged = self::stored(self::DEF)['upload'];

        foreach ([false, true] as $dry) {
            $r = Service::startStaged($def, $dry, AuthGetUid());
            $this->assertSame(['busy', $check], [$r->code, $r->runId]);
        }
        $this->assertSame($staged, self::stored(self::DEF)['upload']);
        $this->assertCount(2, self::storedFiles(), 'the waiting file and the copy of the check - no copy of a refused dry run');
    }

    public function test_startStaged_refusedDefinition_keepsTheFile(): void
    {
        $def    = self::uploadDefinition();
        $staged = self::staged($def);
        self::storedSet(self::DEF, 'mapping', '{"rows":[{"to":"text...........9","t":"copyfield","p":{"field2copy":"key"}}]}');
        self::storedSet(self::DEF, 'key_fields', '["text...........9"]');

        foreach ([false, true] as $dry) {
            $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::startStaged($def, $dry, AuthGetUid())));
        }
        $this->assertSame($staged, self::stored(self::DEF)['upload']);
        $this->assertSame([ImportFile::dirOf(self::SLICE) . '/' . $staged], self::storedFiles());
    }

    /** a commit that fails leaves the file waiting */
    public function test_startStaged_commitFails_keepsTheFile(): void
    {
        $def    = self::uploadDefinition();
        $staged = self::staged($def);
        TableDb::$commitFails = true;
        try {
            Service::startStaged($def, false, AuthGetUid());
            $this->fail('the commit fails');
        } catch (\RuntimeException) {
        } finally {
            TableDb::$commitFails = false;
        }

        $this->assertSame($staged, self::stored(self::DEF)['upload']);
        $this->assertSame([ImportFile::dirOf(self::SLICE) . '/' . $staged], self::storedFiles());
    }

    public function test_startStaged_noFile_isNeedsFile(): void
    {
        $def = self::uploadDefinition();
        foreach ([false, true] as $dry) {
            $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::startStaged($def, $dry, AuthGetUid())));
        }
        // the week-old sweep deleted the file, the name stayed
        self::storedSet(self::DEF, 'upload', ImportFile::newName());
        foreach ([false, true] as $dry) {
            $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::startStaged($def, $dry, AuthGetUid())));
        }
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::storedFiles());
    }

    public function test_startStaged_whoMayNotUpload_isForbidden(): void
    {
        $def    = self::uploadDefinition();
        $staged = self::staged($def);
        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS . PS_FEEDING);

        foreach ([false, true] as $dry) {
            $this->assertSame(['invalid', 'FORBIDDEN'], self::codeOf(Service::startStaged($def, $dry, AuthGetUid())));
        }
        $this->assertSame([ImportFile::dirOf(self::SLICE) . '/' . $staged], self::storedFiles());
    }

    public function test_start_disabledManualStarts(): void
    {
        $def = self::definition(['enabled' => '']);

        $this->assertSame('queued', Service::start($def, 'run', [], 'manual', AuthGetUid())->code);
    }

    public function test_start_manualWithoutFeedingRefused(): void
    {
        $def = self::definition();
        self::perms(PS_EDIT_ALL_ITEMS, PS_FEEDING);

        $this->assertSame(['invalid', 'FORBIDDEN'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
    }

    /** the definition of another slice is the same as none */
    public function test_start_definitionOfAnotherSliceUnknown(): void
    {
        self::definition([], self::DEF, self::OTHER);
        $posing = new Definition();
        $posing->setNew(self::DEF, self::SLICE, 'prices');

        $this->assertSame('unknown', Service::start($posing, 'run', [], 'manual', AuthGetUid())->code);
        $this->assertSame([], self::runIds());
    }

    public function test_start_streamsOptionMustBeKnown(): void
    {
        $def = self::definition();

        $this->assertSame(['invalid', 'STREAMS'], self::codeOf(Service::start($def, 'run', ['streams' => ['s1', 's9']], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
    }

    public function test_start_badOptionsInvalid(): void
    {
        $def = self::definition();

        $this->assertSame(['invalid', 'MODE'], self::codeOf(Service::start($def, 'all', [], 'manual', AuthGetUid())));
        foreach ([['limit' => 0], ['limit' => '5'], ['streams' => []], ['dry' => 1], ['ttl' => 5]] as $opt) {
            $this->assertSame(['invalid', 'OPTIONS'], self::codeOf(Service::start($def, 'run', $opt, 'manual', AuthGetUid())), json_encode($opt, JSON_THROW_ON_ERROR));
        }
        // the run would end it in error: a check stores nothing to try out
        $this->assertSame(['invalid', 'OPTIONS'], self::codeOf(Service::start($def, 'check', ['dry' => true], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
    }

    public function test_start_cleansOldRuns(): void
    {
        $def = self::definition();
        $old = [];
        for ($n = 1; $n <= 22; $n++) {
            $old[$n] = self::importRun();
            self::storedSet($old[$n], 'state', 'done');
            self::storedSet($old[$n], 'finished', (string) (1000 + $n));
        }
        TableDb::$tables['toexecute'] = [];

        $r = Service::start($def, 'run', [], 'manual', AuthGetUid());

        $this->assertSame('queued', $r->code);
        $this->assertEqualsCanonicalizing([...array_slice($old, 2), $r->runId], self::runIds(), 'the two oldest go, the new run is not counted');
    }

    /** the mapping shows the items of the newest dry run, and the page when the data last changed */
    public function test_cleanup_keepsTheNewestFinishedDryRun(): void
    {
        $def  = self::definition();
        $runs = [];
        $make = static function (array $props) use (&$runs): string {
            $id = self::importRun();
            foreach ($props + ['state' => 'done', 'finished' => (string) (1000 + count($runs))] as $property => $value) {
                self::storedSet($id, $property, $value);
            }
            return $runs[] = $id;
        };
        $olderDry = $make(['dry' => '1']);
        $dry      = $make(['dry' => '1']);
        $import   = $make([]);
        $endedDry = $make(['dry' => '1', 'state' => 'ended']);
        $dryCheck = $make(['dry' => '1', 'mode' => 'check']);
        $checks   = [];
        for ($n = 1; $n <= 22; $n++) {
            $checks[] = $make(['mode' => 'check']);
        }
        TableDb::$tables['toexecute'] = [];

        $r = Service::start($def, 'run', [], 'manual', AuthGetUid());

        $this->assertSame('queued', $r->code);
        $this->assertEqualsCanonicalizing([$dry, $import, ...array_slice($checks, 2), $r->runId], self::runIds(), 'the newest import and done dry run stay past the 20 newest');
        $this->assertSame([$olderDry, $endedDry, $dryCheck, $checks[0], $checks[1]], array_values(array_diff($runs, self::runIds())));
    }

    /** the rows of the newest check are what the source tab shows and the mapping is written from -
     *  of the one that passed, and of the newest one that is over */
    public function test_cleanup_keepsTheNewestChecks(): void
    {
        $def  = self::definition();
        $runs = [];
        $make = static function (array $props) use (&$runs): string {
            $id = self::importRun();
            foreach ($props + ['state' => 'done', 'finished' => (string) (1000 + count($runs))] as $property => $value) {
                self::storedSet($id, $property, $value);
            }
            return $runs[] = $id;
        };
        $olderCheck = $make(['mode' => 'check']);
        $check      = $make(['mode' => 'check']);
        $failed     = $make(['mode' => 'check', 'state' => 'ended']);
        $imports    = [];
        for ($n = 1; $n <= 22; $n++) {
            $imports[] = $make([]);
        }
        TableDb::$tables['toexecute'] = [];

        $r = Service::start($def, 'run', [], 'manual', AuthGetUid());

        $this->assertSame('queued', $r->code);
        $this->assertSame([$olderCheck, $imports[0], $imports[1]], array_values(array_diff($runs, self::runIds())));
    }

    /** a dry run reads 500 source items unless told; a real one all of them */
    public function test_start_dryRunDefaultLimit500(): void
    {
        $cases = [
            [['dry' => true], '1', '500'],
            [['dry' => true, 'limit' => 10], '1', '10'],
            [['dry' => false], '', ''],
            [['limit' => 7], '', '7'],
        ];
        foreach ($cases as $n => [$opt, $dry, $limit]) {
            $id = sprintf('%032x', $n + 1);
            $r  = Service::start(self::definition([], $id), 'run', $opt, 'manual', AuthGetUid());
            $this->assertSame([$dry, $limit], [self::stored($r->runId)['dry'], self::stored($r->runId)['limit']], json_encode($opt, JSON_THROW_ON_ERROR));
        }
    }

    // ------------------------------------------------------------ resume(), end()

    /** whoever started a run by hand waits for the queue - unless the page answered it itself; a plan waits for nobody */
    public function test_hurryQueue_onlyAfterARunSomeoneWaitsFor(): void
    {
        Service::hurryQueue();   // nothing left of another test
        $def = self::definition();
        self::storedPerms(['uid-9' => [self::SLICE => PS_FEEDING]]);

        $this->assertFalse(Service::hurryQueue(), 'nothing started');

        $check = Service::start($def, 'check', [], 'manual', AuthGetUid());
        $this->assertSame('queued', $check->code);
        Service::waitsNoMore();
        $this->assertFalse(Service::hurryQueue(), 'a check its page took the steps of');
        Service::end($check->runId, AuthGetUid());

        $long = Service::start($def, 'check', [], 'manual', AuthGetUid());
        $this->assertTrue(Service::hurryQueue(), 'a check the page left to the queue');
        Service::end($long->runId, AuthGetUid());

        $plan = Service::start($def, 'run', [], 'plan:' . self::TASK, 'uid-9');
        $this->assertSame('queued', $plan->code);
        $this->assertFalse(Service::hurryQueue(), 'a planned start');

        $busy = Service::start($def, 'run', [], 'manual', AuthGetUid());
        $this->assertSame('busy', $busy->code);
        $this->assertFalse(Service::hurryQueue(), 'nothing queued');
        Service::end($plan->runId, AuthGetUid());

        $this->assertSame('queued', Service::start($def, 'run', ['dry' => true], 'manual', AuthGetUid())->code);
        $this->assertTrue(Service::hurryQueue(), 'a dry run started by hand');
        $this->assertFalse(Service::hurryQueue(), 'asked once');
    }

    public function test_hurryQueue_afterContinue(): void
    {
        Service::hurryQueue();
        $id = Service::start(self::definition(), 'run', [], 'plan:' . self::TASK, AuthGetUid())->runId;
        self::storedSet($id, 'state', 'error');
        self::storedSet($id, 'error_code', 'TRANSPORT');
        TableDb::$tables['toexecute'] = [];

        $this->assertSame('queued', Service::resume($id, AuthGetUid())->code);

        $this->assertTrue(Service::hurryQueue());
    }

    public function test_resume_andEnd_checkMayControl(): void
    {
        $def = self::definition();
        $id  = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($id, 'state', 'error');
        self::storedSet($id, 'error_code', 'TRANSPORT');
        TableDb::$tables['toexecute'] = [];
        self::perms(PS_EDIT_ALL_ITEMS, PS_FEEDING);
        $before = TableDb::$tables;

        $this->assertSame('unknown', Service::resume($id, AuthGetUid())->code, 'as a run that is not there');
        try {
            Service::end($id, AuthGetUid());
            $this->fail('ended without the right');
        } catch (BatchFailed $e) {
            $this->assertSame('UNKNOWN', $e->reason);
        }
        $this->assertSame($before, TableDb::$tables);
        $this->assertSame('unknown', Service::resume('ffffffffffffffffffffffffffffffff', AuthGetUid())->code);

        self::perms(PS_FEEDING, '');
        $this->assertSame(['queued', $id], [Service::resume($id, AuthGetUid())->code, $id]);
        $this->assertSame(['running', ''], [self::stored($id)['state'], self::stored($id)['error_code']]);
        $this->assertSame(['Import_' . self::DEF], array_column(self::queue(), 'selector'));
        $this->assertSame(['busy', 'WRONG_STATE'], self::codeOf(Service::resume($id, AuthGetUid())), 'its step is queued to run now');

        Service::end($id, AuthGetUid());
        $this->assertSame('ended', self::stored($id)['state']);
        $this->assertSame(['invalid', 'WRONG_STATE'], self::codeOf(Service::resume($id, AuthGetUid())), 'an ended run does not go on');
    }

    /** Continue is a manual action: the slices in the run's settings are checked for who continues */
    public function test_resume_rechecksSliceSettings(): void
    {
        $def = self::definition(['settings' => '{"slice":"' . self::OTHER . '"}']);
        $id  = Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())->runId;
        self::storedSet($id, 'state', 'error');
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);

        $this->assertSame(['invalid', 'SLICE'], self::codeOf(Service::resume($id, AuthGetUid())));
        $this->assertSame('error', self::stored($id)['state']);

        self::perms(PS_FEEDING, PS_FEEDING);
        self::storedSet($id, 'snapshot', '{"slice":"' . self::SLICE . '","source":"' . self::SOURCE . '","settings":"{broken"}');
        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::resume($id, AuthGetUid())));

        self::storedSet($id, 'snapshot', '{"slice":"' . self::SLICE . '","source":"' . self::SOURCE . '","settings":"{\\"slice\\":\\"' . self::OTHER . '\\"}"}');
        $this->assertSame('queued', Service::resume($id, AuthGetUid())->code);
    }

    public function test_end_ofEndedRunRefused(): void
    {
        $id = Service::start(self::definition(), 'run', [], 'manual', AuthGetUid())->runId;
        Service::end($id, AuthGetUid());

        $this->expectExceptionObject(new BatchFailed('WRONG_STATE'));
        Service::end($id, AuthGetUid());
    }

    /** waiting for its retry, or hanging with no step for hours: Continue tries now */
    public function test_resume_waitingOrStuckTriesNow(): void
    {
        $id = Service::start(self::definition(), 'run', [], 'manual', AuthGetUid())->runId;
        foreach (['waiting' => [(string) (time() + 1800), (string) time()], 'stuck' => ['', '1000']] as $case => [$nextAt, $started]) {
            TableDb::$tables['toexecute'] = [];
            self::storedSet($id, 'next_at', $nextAt);
            self::storedSet($id, 'started', $started);

            $this->assertSame(['queued', ''], self::codeOf(Service::resume($id, AuthGetUid())), $case);
            $this->assertSame(['Import_' . self::DEF], array_column(self::queue(), 'selector'), $case);
        }
    }

    /** its step died holding the lease: Continue tries now, the failures stay, and once only */
    public function test_resume_deadStepTriesNowKeepsFailures(): void
    {
        $id = Service::start(self::definition(), 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($id, 'lease', (string) (time() - Run::DEAD_GRACE));
        self::storedSet($id, 'lease_tok', 'dead-step');
        self::storedSet($id, 'failures', '2');

        $this->assertSame(['queued', ''], self::codeOf(Service::resume($id, AuthGetUid())));
        $this->assertSame(['running', '2'], [self::stored($id)['state'], self::stored($id)['failures']]);
        $this->assertSame(['Import_' . self::DEF], array_column(self::queue(), 'selector'));
        $this->assertSame(['busy', 'WRONG_STATE'], self::codeOf(Service::resume($id, AuthGetUid())), 'its step is queued to run now');
    }

    // ------------------------------------------------------------ changeSettings()

    public function test_changeSettings_endsRunAndDropsStateAtomically(): void
    {
        $def = self::definition(['settings' => '{"territory":"cz"}']);
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::ownedRecords();
        $before = TableDb::$tables;
        // the definition's own write fails last - the end of the run and the deletes must go with it
        TableDb::$fail = static fn(string $sql): bool => str_starts_with($sql, 'INSERT') && str_contains($sql, "'settings'");

        $thrown = null;
        try {
            Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the failed write is reported');
        $this->assertSame($before, TableDb::$tables, 'all or nothing');

        TableDb::$fail = null;
        TableDb::$log  = [];
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['territory' => 'sk', 'from_year' => '2006'], AuthGetUid())->refusal());
        $this->assertTrue(self::lockedBeforeRun(self::DEF), 'under the lock a start takes');

        $stored = self::stored(self::DEF);
        $this->assertSame(['territory' => 'sk', 'from_year' => '2006'], json_decode($stored['settings'], true));
        $this->assertSame(self::SOURCE, $stored['source']);
        $this->assertSame('ended', self::stored($run)['state']);
        $this->assertSame('SETTINGS_CHANGED', json_decode(self::stored($run)['progress'], true)['note']);
        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertNull(Catalog::forDefinition(self::DEF));
        $this->assertSame(['BatchClose_' . $run], array_column(self::queue(), 'selector'), 'no step of the run is left');
    }

    public function test_changeSettings_sliceSettingWithoutFeedingRefused(): void
    {
        $def = self::definition();
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);
        $before = TableDb::$tables;

        $this->assertSame('The setting "Slice of definitions" names a slice whose feeding you do not manage.', Service::changeSettings($def, self::SOURCE, ['slice' => self::OTHER], AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);

        self::perms(PS_FEEDING, PS_FEEDING);
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['slice' => self::OTHER], AuthGetUid())->refusal());
        $this->assertSame(['slice' => self::OTHER], json_decode(self::stored(self::DEF)['settings'], true));
    }

    /** a slice setting goes into expressions of the source - only a slice id gets through, as it is stored */
    public function test_changeSettings_sliceSettingStrict(): void
    {
        $def = self::definition();
        self::perms(PS_FEEDING, PS_FEEDING);
        $before = TableDb::$tables;
        $bad    = [
            'expression' => self::SLICE . ':x}{item:' . self::ITEM . ':_#HEADLINE}{x:',
            'upper case' => strtoupper(self::SLICE),
            '33 digits'  => self::SLICE . 'a',
            'a site'     => self::SITE,
            'no module'  => self::ITEM,
            'two'        => self::SLICE . ',' . self::OTHER,
        ];
        foreach ($bad as $case => $value) {
            $this->assertSame('The setting "Slice of definitions" of the import source is not valid.', Service::changeSettings($def, self::SOURCE, ['slice' => $value], AuthGetUid())->refusal(), $case);
        }
        $this->assertSame($before, TableDb::$tables);
        $this->assertSame([], \ServiceSource::$created, 'no code of the source ran');

        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['slice' => " " . self::SLICE . "\n", 'territory' => self::OTHER], AuthGetUid())->refusal());
        $this->assertSame([['slice' => self::SLICE, 'territory' => self::OTHER]], \ServiceSource::$created, 'the source gets the id alone; free text is the source\'s to escape');
        $this->assertSame(['slice' => self::SLICE, 'territory' => self::OTHER], json_decode(self::stored(self::DEF)['settings'], true));
    }

    public function test_changeSettings_mappingOnlyKeepsRun(): void
    {
        $def = self::definition(['settings' => '{"territory":"cz","from_year":"2006"}']);
        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::ownedRecords();
        $queue = self::queue();

        $this->assertSame('SAME', Service::resetMapping($def, AuthGetUid())->code, 'the mapping the source gives is stored already');
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['from_year' => '2006', 'territory' => 'cz'], AuthGetUid())->refusal(), 'the same settings in another order');

        $this->assertSame('running', self::stored($run)['state'], 'the run works with its snapshot');
        $this->assertNotNull(StreamState::forDefinition(self::DEF));
        $this->assertNotNull(Catalog::forDefinition(self::DEF));
        $this->assertSame($queue, self::queue());
        $this->assertSame((new \ServiceSource())->defaultMapping()->toJson(), self::stored(self::DEF)['mapping']);
        $this->assertSame(['headline........'], json_decode(self::stored(self::DEF)['key_fields'], true));
        $this->assertSame('update', self::stored(self::DEF)['store_mode']);
        $this->assertSame(['1'], json_decode(self::stored(self::DEF)['validate'], true));
        $this->assertSame('{recompute:x}', self::stored(self::DEF)['after_stream']);
    }

    public function test_changeSettings_sourceChangeTakesItsMapping(): void
    {
        $def = self::definition(['source' => 'custom:gone', 'settings' => '{"old":"1"}']);
        $run = self::importRun();
        self::ownedRecords();

        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['territory' => 'cz'], AuthGetUid())->refusal());

        $stored  = self::stored(self::DEF);
        $default = (new \ServiceSource())->defaultMapping();
        $this->assertSame([self::SOURCE, '{"territory":"cz"}'], [$stored['source'], $stored['settings']]);
        $this->assertSame([$default->toJson(), '["headline........"]', 'update', '["1"]', '{recompute:x}'], [$stored['mapping'], $stored['key_fields'], $stored['store_mode'], $stored['validate'], $stored['after_stream']]);
        $this->assertSame('ended', self::stored($run)['state']);
        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertNull(Catalog::forDefinition(self::DEF));
    }

    public function test_changeSettings_sourceChangeNotFittingRefused(): void
    {
        $def = self::definition(['source' => 'custom:gone']);
        self::importRun();
        self::ownedRecords();
        \ServiceSource::$mapping = new Mapping([['to' => 'text...........9', 't' => 'copyfield', 'p' => ['field2copy' => 'key']]], ['text...........9']);
        $before = TableDb::$tables;

        $this->assertSame('The mapping fills a field the slice does not have: text...........9. (UNKNOWN_FIELD)', Service::changeSettings($def, self::SOURCE, [], AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    /** a run in error whose step still holds its lease ends too; a new run waits for the lease */
    public function test_changeSettings_erroredRunWithLeaseEnded(): void
    {
        $def = self::definition();
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($run, 'state', 'error');
        self::storedSet($run, 'lease', (string) (time() + 60));
        self::storedSet($run, 'lease_tok', 'tok');
        self::ownedRecords();

        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());

        $this->assertSame('ended', self::stored($run)['state']);
        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertSame(['busy', 'LEASE'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
    }

    public function test_changeSettings_runFinishedMeanwhile(): void
    {
        $def = self::definition();
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        // its last step ends between the list of unfinished runs and the lock of the run
        TableDb::$answer = static function (string $sql) use ($run): ?array {
            if (str_contains($sql, $run) && str_ends_with($sql, ' FOR UPDATE')) {
                TableDb::$answer = null;
                self::storedSet($run, 'state', 'done');
            }
            return null;
        };

        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());

        $this->assertSame('done', self::stored($run)['state']);
        $this->assertSame('{"territory":"sk"}', self::stored(self::DEF)['settings']);
    }

    /** a run the user may not end stops the whole change */
    public function test_changeSettings_runNotToEndChangesNothing(): void
    {
        $def = self::definition();
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::storedSet($run, 'snapshot', '{"slice":"' . self::OTHER . '"}');
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);
        $before = TableDb::$tables;

        try {
            Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal();
            $this->fail('changed while a run of it goes on');
        } catch (BatchFailed $e) {
            $this->assertSame('FORBIDDEN', $e->reason);
        }
        $this->assertSame($before, TableDb::$tables);
    }

    public function test_changeSettings_emptyOrBrokenStoredSettings(): void
    {
        $def = self::definition(['settings' => '{"territory":"cz"}']);

        $this->assertNull(Service::changeSettings($def, self::SOURCE, [], AuthGetUid())->refusal());
        $this->assertSame('', self::stored(self::DEF)['settings']);

        // what cannot be read is no setting the user keeps
        self::storedSet(self::DEF, 'settings', '{broken');
        $run = Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid());
        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf($run));
        $this->assertNull(Service::changeSettings($def, self::SOURCE, [], AuthGetUid())->refusal());
        $this->assertSame('', self::stored(self::DEF)['settings']);
    }

    public function test_changeSettings_bugOfSourceLogged(): void
    {
        $def = self::definition();
        \ServiceSource::$refuse = new SourceRefused('AUTH');
        $this->assertSame('The import source refused these settings.', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertSame('The import source did not give its mapping.', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame([], self::logged(), 'a refusal is the page\'s to show');

        \ServiceSource::$refuse = new \RuntimeException('at token=s3cr3t');
        $this->assertSame('The import source refused these settings.', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertSame('The import source did not give its mapping.', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertCount(2, self::logged());
        $this->assertStringNotContainsString('s3cr3t', implode(' ', self::logged()));
    }

    // settings each valid alone, but not together - the source says so, its code did not fail
    public function test_changeSettings_settingsRefusedBySource(): void
    {
        $def    = self::definition(['settings' => '{"territory":"cz"}']);
        $before = TableDb::$tables;
        \ServiceSource::$refuse = new SourceRefused('SETTINGS', 'The key column must be one of the columns');

        $words = new ChangeResult('SETTINGS', '', 'The key column must be one of the columns');
        $this->assertEquals($words, Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid()));
        $this->assertEquals($words, Service::resetMapping($def, AuthGetUid()));
        $this->assertSame('The import source refused these settings: The key column must be one of the columns', $words->refusal());
        $this->assertSame($before, TableDb::$tables);
        $this->assertSame([], self::logged());

        \ServiceSource::$refuse = new SourceRefused('SETTINGS');
        $this->assertEquals(new ChangeResult('SETTINGS'), Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid()), 'no words of the source');
        $this->assertSame('A setting of the import source is not valid.', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
    }

    /** the source's words pass redact(), have control characters encoded and are cut; other refusals carry none */
    public function test_changeSettings_settingsRefusalTextIsCleaned(): void
    {
        if (!defined('AA_APIKEY_D4WORDS')) {
            define('AA_APIKEY_D4WORDS', 'w0rds-s3cr3t');
        }
        $def = self::definition();
        \ServiceSource::$credentials = [['vendor' => 'd4words', 'context' => '']];
        $GLOBALS['r_superuser']      = [AA_ID => true];
        \ServiceSource::$refuse      = new SourceRefused('SETTINGS', "missing: importer\nkey w0rds-s3cr3t " . str_repeat('x', 500));

        $message = Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->message;
        $this->assertStringStartsWith('missing: importer%0Akey *** x', $message);
        $this->assertSame(Context::REMARK_CHARS, mb_strlen($message));
        $this->assertSame($message, Service::resetMapping($def, AuthGetUid())->message);

        \ServiceSource::$refuse = new SourceRefused('AUTH', 'a text of another refusal');
        $this->assertSame('', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->message);
    }

    public function test_changeSettings_deniedWithoutFeeding(): void
    {
        $def = self::definition();
        self::perms(PS_EDIT_ALL_ITEMS . PS_EDIT, PS_FEEDING);
        $before = TableDb::$tables;

        $this->assertSame('Only a user who manages the feeding of the slice may change its imports.', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
        $this->assertSame([], \ServiceSource::$created, 'no code of the source ran');
    }

    public function test_changeSettings_badSettingsRefused(): void
    {
        $def    = self::definition();
        $before = TableDb::$tables;

        $this->assertSame('The setting "password" of the import source is not valid.', Service::changeSettings($def, self::SOURCE, ['password' => 'x'], AuthGetUid())->refusal());
        $this->assertSame('The setting "Territory" of the import source is not valid.', Service::changeSettings($def, self::SOURCE, ['territory' => ['a']], AuthGetUid())->refusal());
        $this->assertSame('The setting "Territory" of the import source is not valid.', Service::changeSettings($def, self::SOURCE, ['territory' => "\xff\xfe"], AuthGetUid())->refusal());
        $this->assertSame('The import source is not available.', Service::changeSettings($def, 'custom:gone', [], AuthGetUid())->refusal());
        \ServiceSource::$refuse = new SourceRefused('DEFINITION');
        $this->assertSame('The import source refused these settings.', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);

        $posing = new Definition();
        $posing->setNew(self::DEF, self::OTHER, 'prices');
        self::perms(PS_FEEDING, PS_FEEDING);
        \ServiceSource::$refuse = null;
        $this->assertSame('Only a user who manages the feeding of the slice may change its imports.', Service::changeSettings($posing, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    /** a slice id declared without SliceIdSetting is still a slice the step reads */
    public function test_changeSettings_looseSliceIdChecked(): void
    {
        $def = self::definition();
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);
        $before = TableDb::$tables;

        $this->assertSame('The setting "Another slice" names a slice whose feeding you do not manage.', Service::changeSettings($def, self::SOURCE, ['other' => strtoupper(self::OTHER)], AuthGetUid())->refusal());
        $this->assertSame('The setting "Territory" names a slice whose feeding you do not manage.', Service::changeSettings($def, self::SOURCE, ['territory' => ' ' . self::OTHER], AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);

        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['other' => self::ITEM, 'territory' => self::SITE], AuthGetUid())->refusal(), 'ids of no slice');
        self::perms(PS_FEEDING, PS_FEEDING);
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['other' => strtoupper(self::OTHER)], AuthGetUid())->refusal(), 'the right to the slice, however the id is written');
    }

    /** an id inside free text reaches a command that splits it - {ids:<A>-<B>} reads B */
    public function test_changeSettings_embeddedSliceIdsChecked(): void
    {
        $def = self::definition();
        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);
        $before   = TableDb::$tables;
        $embedded = [self::SLICE . '-' . self::OTHER, self::SLICE . ',' . self::OTHER, 'x' . strtoupper(self::OTHER) . 'y'];

        foreach ($embedded as $value) {
            $this->assertSame('The setting "Territory" names a slice whose feeding you do not manage.', Service::changeSettings($def, self::SOURCE, ['territory' => $value], AuthGetUid())->refusal(), $value);
        }
        $this->assertSame($before, TableDb::$tables);
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['territory' => 'x' . self::ITEM . '-' . self::SLICE], AuthGetUid())->refusal(), 'an item and the own slice');

        self::perms(PS_FEEDING, PS_FEEDING);
        foreach ($embedded as $value) {
            $this->assertNull(Service::changeSettings($def, self::SOURCE, ['territory' => $value], AuthGetUid())->refusal(), $value);
        }
    }

    /** int, bool and date validators hand the value back as an int - it is stored, and goes on, as text */
    public function test_changeSettings_numberAndBoolSettings(): void
    {
        $def = self::definition();

        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['year' => '2006', 'active' => '1'], AuthGetUid())->refusal());
        $this->assertSame('{"year":"2006","active":"1"}', self::stored(self::DEF)['settings']);
        $this->assertSame(['year' => '2006', 'active' => '1'], \ServiceSource::$created[array_key_last(\ServiceSource::$created)]);
        $this->assertSame('The setting "From year" of the import source is not valid.', Service::changeSettings($def, self::SOURCE, ['year' => 'MMVI'], AuthGetUid())->refusal());

        $this->assertNull(Service::resetMapping($def, AuthGetUid())->refusal());
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid());
        $this->assertSame('queued', $run->code);
        self::storedSet($run->runId, 'state', 'error');
        $this->assertSame('queued', Service::resume($run->runId, AuthGetUid())->code);
    }

    /** the mapping follows the settings: a slice another user set must not stay in its expressions */
    public function test_changeSettings_settingsRebuildMapping(): void
    {
        $def = self::definition();
        self::perms(PS_FEEDING, PS_FEEDING);
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['slice' => self::OTHER], AuthGetUid())->refusal());
        $this->assertNull(Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame(['{ids:' . self::OTHER . '}'], json_decode(self::stored(self::DEF)['validate'], true));

        self::perms(PS_FEEDING, PS_EDIT_ALL_ITEMS);
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['slice' => self::SLICE], AuthGetUid())->refusal());

        $this->assertSame(['{ids:' . self::SLICE . '}'], json_decode(self::stored(self::DEF)['validate'], true));
        $this->assertStringNotContainsString(self::OTHER, json_encode(self::stored(self::DEF), JSON_THROW_ON_ERROR));

        \ServiceSource::$mapping = new Mapping([['to' => 'text...........9', 't' => 'copyfield', 'p' => ['field2copy' => 'key']]], ['text...........9']);
        $before = TableDb::$tables;
        $this->assertSame('The mapping fills a field the slice does not have: text...........9. (UNKNOWN_FIELD)', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    public function test_changeSettings_definitionOfAnotherSliceRunsNoSourceCode(): void
    {
        self::definition();
        $posing = new Definition();
        $posing->setNew(self::DEF, self::OTHER, 'prices');
        self::perms(PS_FEEDING, PS_FEEDING);
        \ServiceSource::$failProperties = new \RuntimeException('a bug');

        // answered as a missing right: the page must not learn which ids are imports of other slices
        $this->assertSame('Only a user who manages the feeding of the slice may change its imports.', Service::changeSettings($posing, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertSame([], \ServiceSource::$created);
        $this->assertSame([], self::logged());
    }

    public function test_changeSettings_blankAndLongValues(): void
    {
        $def = self::definition();

        // what a form posts for the fields left blank is not stored: nothing changed
        $this->assertSame('SAME', Service::changeSettings($def, self::SOURCE, ['territory' => "  \t", 'slice' => ''], AuthGetUid())->code, 'an optional slice may stay empty');
        $this->assertSame('', self::stored(self::DEF)['settings']);

        $this->assertSame('The setting "Territory" of the import source is not valid.', Service::changeSettings($def, self::SOURCE, ['territory' => str_repeat('a', 1001)], AuthGetUid())->refusal());
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['territory' => str_repeat('a', 1000)], AuthGetUid())->refusal());
        $this->assertNull(Service::changeSettings($def, self::SOURCE, ['code' => str_repeat('b', 1500)], AuthGetUid())->refusal(), 'a property with its own maximum');
        $this->assertSame('The setting "Code" of the import source is not valid.', Service::changeSettings($def, self::SOURCE, ['code' => str_repeat('b', 2001)], AuthGetUid())->refusal());
    }

    public function test_changeSettings_propertiesOfSourceFailing(): void
    {
        $def = self::definition();
        \ServiceSource::$failProperties = new \RuntimeException('at token=s3cr3t');

        $this->assertSame('The import source refused these settings.', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertCount(1, self::logged());
        $this->assertSame(['invalid', 'SOURCE'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
    }

    /** a form posts every field: blank ones and an unchecked checkbox change nothing, also against older stored settings */
    public function test_changeSettings_blankAndOffAreUnchanged(): void
    {
        $def = self::definition(['settings' => '{"territory":"cz","from_year":"","active":"0"}']);
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        $all = ['territory' => 'cz', 'from_year' => '', 'slice' => '', 'other' => '', 'code' => ' ', 'year' => '', 'active' => '0'];

        $this->assertSame('SAME', Service::changeSettings($def, self::SOURCE, $all, AuthGetUid())->code);
        $this->assertSame(Run::RUNNING, self::stored($run)['state']);

        $this->assertSame('CHANGED', Service::changeSettings($def, self::SOURCE, ['active' => '1'] + $all, AuthGetUid())->code);
        $this->assertSame(['active' => '1', 'territory' => 'cz'], json_decode(self::stored(self::DEF)['settings'], true));
        $this->assertSame('CHANGED', Service::changeSettings($def, self::SOURCE, $all, AuthGetUid())->code, 'switched off');
        $this->assertSame(['territory' => 'cz'], json_decode(self::stored(self::DEF)['settings'], true));
    }

    /** a form made from other stored settings - another user saved meanwhile - changes nothing */
    public function test_changeSettings_staleFormRefused(): void
    {
        $def  = self::definition(['settings' => '{"territory":"cz"}']);
        $hash = Service::settingsHash($def);
        $this->assertSame('CHANGED', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid(), $hash)->code);
        $before = TableDb::$tables;

        $result = Service::changeSettings($def, self::SOURCE, ['territory' => 'at'], AuthGetUid(), $hash);

        $this->assertSame('STALE', $result->code);
        $this->assertStringContainsString('changed meanwhile', (string) $result->refusal());
        $this->assertSame($before, TableDb::$tables);
        $fresh = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $this->assertNotSame($hash, Service::settingsHash($fresh));
        $this->assertSame('CHANGED', Service::changeSettings($fresh, self::SOURCE, ['territory' => 'at'], AuthGetUid(), Service::settingsHash($fresh))->code);

        // the source changed meanwhile, its settings stayed empty
        $gone = self::definition(['source' => 'custom:gone'], 'abababababababababababababababab');
        $hash = Service::settingsHash($gone);
        $this->assertSame('CHANGED', Service::changeSettings($gone, self::SOURCE, [], AuthGetUid(), $hash)->code);
        $this->assertSame('STALE', Service::changeSettings($gone, self::SOURCE, ['territory' => 'cz'], AuthGetUid(), $hash)->code);
    }

    /** the feeding right runs an import whose source uses keys, a superadmin changes it - and the user learns why */
    public function test_changeSettings_keysSourceRefusedWithReason(): void
    {
        $def = self::definition();
        \ServiceSource::$credentials = [['vendor' => 'csu', 'context' => '']];

        $this->assertSame('KEYS', Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->code);
        $this->assertSame('KEYS', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertSame('queued', Service::start($def, 'run', [], 'manual', AuthGetUid())->code, 'it still runs');

        self::perms(PS_EDIT_ALL_ITEMS, PS_FEEDING);
        $this->assertSame('FORBIDDEN', Service::resetMapping($def, AuthGetUid())->code, 'no feeding at all');
    }

    // ------------------------------------------------------------ baseline: the state of the source recorded

    /** it records versions no import fetched - a decision of a user at the page, never of a plan */
    public function test_baseline_notFromPlannedTask(): void
    {
        $def = self::definition();

        foreach (['plan:' . self::TASK, 'event:' . self::TASK] as $trigger) {
            $this->assertSame(['invalid', 'MODE'], self::codeOf(Service::start($def, 'baseline', [], $trigger, AuthGetUid())), $trigger);
        }
        $this->assertSame(['invalid', 'OPTIONS'], self::codeOf(Service::start($def, 'baseline', ['dry' => true], 'manual', AuthGetUid())), 'nothing to try out');
        $this->assertSame([], self::runIds());
        $this->assertSame([], self::baselinesLogged());

        $r = Service::start($def, 'baseline', [], 'manual', AuthGetUid());
        $this->assertSame('queued', $r->code);
        $this->assertSame(['baseline', 'manual', ''], [self::stored($r->runId)['mode'], self::stored($r->runId)['trigger'], self::stored($r->runId)['dry']]);
        $this->assertSame(['#' . self::DEF . ' ' . $r->runId . ' ' . AuthGetUid()], self::baselinesLogged(), 'who did it outlives the run');
    }

    public function test_baseline_busyRefused(): void
    {
        $def   = self::definition();
        $first = Service::start($def, 'run', [], 'manual', AuthGetUid());

        $this->assertSame(['busy', $first->runId, 'running'], [($r = Service::start($def, 'baseline', [], 'manual', AuthGetUid()))->code, $r->runId, $r->reason]);
        self::storedSet($first->runId, 'state', Run::ERROR);
        $this->assertSame(['busy', 'error'], [($r = Service::start($def, 'baseline', [], 'manual', AuthGetUid()))->code, $r->reason], 'as for any start by hand');
        $this->assertSame([], self::baselinesLogged());

        self::storedSet($first->runId, 'state', Run::DONE);
        $baseline = Service::start($def, 'baseline', [], 'manual', AuthGetUid());
        $this->assertSame('queued', $baseline->code);
        $this->assertSame(['busy', $baseline->runId], [($r = Service::start($def, 'changed', [], 'manual', AuthGetUid()))->code, $r->runId], 'a baseline is in the way of runs too');
    }

    /** as any change of what the runs are made of: whoever manages the import, a superadmin for a source with keys */
    public function test_baseline_keysSourceSuperadminOnly(): void
    {
        $def = self::definition();
        \ServiceSource::$credentials = [['vendor' => 'csu', 'context' => '']];

        $this->assertSame(['invalid', 'KEYS'], self::codeOf(Service::start($def, 'baseline', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
        self::perms(PS_EDIT_ALL_ITEMS, PS_FEEDING);
        $this->assertSame(['invalid', 'FORBIDDEN'], self::codeOf(Service::start($def, 'baseline', [], 'manual', AuthGetUid())));

        self::perms(PS_FEEDING . PS_EDIT_ALL_ITEMS, PS_EDIT_ALL_ITEMS);
        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertSame('queued', Service::start($def, 'baseline', [], 'manual', AuthGetUid())->code);
    }

    /** Continue of a baseline asks the same right as its start; of another run, the feeding right only */
    public function test_baseline_resumeNeedsTheRightToStartIt(): void
    {
        $def = self::definition();
        \ServiceSource::$credentials = [['vendor' => 'csu', 'context' => '']];
        $GLOBALS['r_superuser']      = [AA_ID => true];
        $r = Service::start($def, 'baseline', [], 'manual', AuthGetUid());
        $this->assertSame('queued', $r->code);
        self::storedSet($r->runId, 'state', Run::ERROR);
        $GLOBALS['r_superuser'] = [AA_ID => false];

        $this->assertSame(['invalid', $r->runId, 'KEYS'], [($c = Service::resume($r->runId, AuthGetUid()))->code, $c->runId, $c->reason]);
        $this->assertSame('error', self::stored($r->runId)['state']);

        self::storedSet($r->runId, 'mode', 'run');
        $this->assertSame('queued', Service::resume($r->runId, AuthGetUid())->code, 'a run of the import needs no more');
        self::storedSet($r->runId, 'mode', 'baseline');
        self::storedSet($r->runId, 'state', Run::ERROR);
        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertSame('queued', Service::resume($r->runId, AuthGetUid())->code);
    }

    /** a source that tells no versions has no state to record: a baseline would only drop the versions known */
    public function test_baseline_sourceWithoutProbeRefused(): void
    {
        $dir = __DIR__ . '/fixtures/definition';
        Registry::setCustomRootForTests(dirname($dir), $dir);
        $def = self::definition(['source' => 'custom:definitionplain']);

        $this->assertSame(['invalid', 'NO_VERSIONS'], self::codeOf(Service::start($def, 'baseline', [], 'manual', AuthGetUid())));
        $this->assertSame([], self::runIds());
        $this->assertSame('queued', Service::start($def, 'check', [], 'manual', AuthGetUid())->code, 'other runs go');
    }

    // ------------------------------------------------------------ resetMapping()

    public function test_resetMapping_brokenStoredSettingsRefused(): void
    {
        $def = self::definition(['settings' => '{broken']);
        $before = TableDb::$tables;

        $this->assertSame('A setting of the import source is not valid.', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    public function test_resetMapping_failingDefaultMappingLogged(): void
    {
        $def = self::definition();
        \ServiceSource::$failMapping = new SourceRefused('AUTH');
        $this->assertSame('The import source did not give its mapping.', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame([], self::logged(), 'the page shows a refusal');

        \ServiceSource::$failMapping = new \RuntimeException('at token=s3cr3t');
        $this->assertSame('The import source did not give its mapping.', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertCount(1, self::logged());
    }

    public function test_resetMapping_deniedWithoutFeeding(): void
    {
        $def = self::definition();
        self::perms(PS_EDIT_ALL_ITEMS . PS_EDIT, PS_FEEDING);
        $before = TableDb::$tables;

        $this->assertSame('Only a user who manages the feeding of the slice may change its imports.', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
        $this->assertSame([], \ServiceSource::$created, 'no code of the source ran');
    }

    public function test_resetMapping_sourceRefusalKeepsMapping(): void
    {
        $def    = self::definition(['settings' => '{"territory":"cz"}']);
        $before = TableDb::$tables;
        \ServiceSource::$refuse = new SourceRefused('DEFINITION');

        $this->assertSame('The import source did not give its mapping.', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame([['territory' => 'cz']], \ServiceSource::$created, 'the source of the stored settings');
        $this->assertSame($before, TableDb::$tables);
    }

    public function test_resetMapping_notFittingKeepsMapping(): void
    {
        $def    = self::definition();
        $before = TableDb::$tables;
        \ServiceSource::$mapping = new Mapping([['to' => 'text...........9', 't' => 'copyfield', 'p' => ['field2copy' => 'key']]], ['text...........9']);

        $this->assertSame('The mapping fills a field the slice does not have: text...........9. (UNKNOWN_FIELD)', Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    /** a mapping without a key would refuse every start - neither a change nor a reset stores it */
    public function test_changeSettingsAndResetMapping_noKeyRefused(): void
    {
        $def    = self::definition();
        $before = TableDb::$tables;
        \ServiceSource::$mapping = new Mapping([['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']]], []);
        $no_key = 'The mapping has no key, so an item already in the slice could not be found again. Tick "Key" at one field at least, on the tab Mapping to fields. (NO_KEY)';

        $this->assertSame($no_key, Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
        $this->assertSame($no_key, Service::resetMapping($def, AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    /** The default of a source that gives no mapping has no key either: a reset does not store it, and an
     *  import holding it (a source of a mapping by hand) does not start - neither becomes an import that
     *  adds every item of the source at each run. */
    public function test_resetMapping_defaultWithoutKey_staysRefusedForARun(): void
    {
        $def    = self::definition();
        $before = TableDb::$tables;
        \ServiceSource::$mapping = new Mapping([]);

        $r = Service::resetMapping($def, AuthGetUid());

        $this->assertSame(['MAPPING', ['NO_KEY']], [$r->code, Mapping::splitProblems($r->detail)]);
        $this->assertSame($before, TableDb::$tables);
        $bare = self::definition(['mapping' => (new Mapping([]))->toJson(), 'key_fields' => '[]'], self::SIBLING);
        $this->assertSame(['NO_KEY'], Definition::mappingOf($bare->snapshot())->runProblems(self::SLICE, true), 'refused for its key alone');
        $s = Service::start($bare, 'run', [], 'manual', AuthGetUid());
        $this->assertSame(['invalid', 'DEFINITION'], [$s->code, $s->reason]);
    }

    public function test_resetMapping_definitionOfAnotherSliceRefused(): void
    {
        self::definition();
        $posing = new Definition();
        $posing->setNew(self::DEF, self::OTHER, 'prices');
        self::perms(PS_FEEDING, PS_FEEDING);
        $before = TableDb::$tables;

        $this->assertSame('The import was not saved - it is not an import of this slice.', Service::resetMapping($posing, AuthGetUid())->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    /** the versions were read with the old mapping - a changed run must not skip a stream by them */
    public function test_resetMapping_dropsStreamStateKeepsCatalog(): void
    {
        $def = self::definition();
        self::ownedRecords();
        $entries = Catalog::forDefinition(self::DEF)?->entries();

        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);

        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertEquals($entries, Catalog::forDefinition(self::DEF)?->entries(), 'the catalog lists the source, whatever the mapping');
        $this->assertSame((new \ServiceSource())->defaultMapping()->toJson(), self::stored(self::DEF)['mapping']);
    }

    public function test_resetMapping_sameMappingChangesNothing(): void
    {
        $def = self::definition();
        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        self::ownedRecords();
        $before = TableDb::$tables;

        $this->assertSame('SAME', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertNull(Service::resetMapping($def, AuthGetUid())->refusal(), 'done, for the page');
        $this->assertSame($before, TableDb::$tables, 'the versions stay true');
    }

    /** the filter decides which rows reach the slice, as the mapping does */
    public function test_resetMapping_filterOnlyDropsStreamState(): void
    {
        $def = self::definition();
        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        self::ownedRecords();
        $m = (new \ServiceSource())->defaultMapping();
        \ServiceSource::$mapping = new Mapping($m->rows, $m->keyFields, $m->storeMode, $m->validate, $m->afterStream, '{ifeq:{_#KEY____}:x:0:1}');

        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertSame('{ifeq:{_#KEY____}:x:0:1}', self::stored(self::DEF)['filter']);
    }

    /** a run in the way would record versions read with the old mapping after they were dropped */
    public function test_resetMapping_refusedWhileRunInTheWay(): void
    {
        $def = self::definition();
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::ownedRecords();
        $before = TableDb::$tables;

        $this->assertEquals(new ChangeResult('BUSY', 'running'), Service::resetMapping($def, AuthGetUid()));
        $this->assertSame($before, TableDb::$tables);

        self::storedSet($run, 'state', 'error');
        $before = TableDb::$tables;
        $this->assertEquals(new ChangeResult('BUSY', 'error'), Service::resetMapping($def, AuthGetUid()), 'a stopped run would go on with the old mapping too');
        $this->assertSame($before, TableDb::$tables);

        Service::end($run, AuthGetUid());
        $baseline = Service::start($def, 'baseline', [], 'manual', AuthGetUid())->runId;
        $before   = TableDb::$tables;
        $this->assertEquals(new ChangeResult('BUSY', 'running'), Service::resetMapping($def, AuthGetUid()), 'a baseline records versions as well');
        $this->assertSame($before, TableDb::$tables);

        Service::end($baseline, AuthGetUid());
        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertSame(['ended', 'ended'], [self::stored($run)['state'], self::stored($baseline)['state']]);
    }

    public function test_resetMapping_changedRunReadsStreamsAgain(): void
    {
        $def = self::definition();
        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        \ServiceSource::$unchangedWhenKnown = true;
        self::changedRun($def);
        $this->assertSame(['s1', 's2', 's3'], array_column(\ServiceSource::$jobCalls, 'stream'));
        \ServiceSource::$jobCalls = [];
        self::changedRun($def);
        $this->assertSame([], \ServiceSource::$jobCalls, 'nothing changed in the source');

        \ServiceSource::$mapping = new Mapping([['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']]], ['headline........'], 'update/insert');
        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        self::changedRun($def);

        $this->assertSame([['stream' => 's1', 'known' => null], ['stream' => 's2', 'known' => null], ['stream' => 's3', 'known' => null]], \ServiceSource::$jobCalls);
    }

    // ------------------------------------------------------------ changeMapping(), mappingHash()

    public function test_changeMapping_storesTheMappingAndMarksItEdited(): void
    {
        $def = self::definition();
        $m   = self::editedMapping();

        $this->assertSame('CHANGED', Service::changeMapping($def, $m, null, AuthGetUid(), Service::mappingHash($def))->code);

        $stored = self::stored(self::DEF);
        $this->assertSame([$m->toJson(), '["relation........"]', 'update', '["{ids:x}"]', '{recompute:y}', '{index:id}'], [$stored['mapping'], $stored['key_fields'], $stored['store_mode'], $stored['validate'], $stored['after_stream'], $stored['filter']]);
        $this->assertSame('1', $stored['mapping_edited']);
        $this->assertTrue(Definition::fresh(self::DEF)?->isMappingEdited());
        $this->assertSame([], \ServiceSource::$created, 'no code of the source ran');
    }

    /** the versions were read with the old mapping - a changed run must not skip a stream by them */
    public function test_changeMapping_dropsTheStreamState(): void
    {
        $def = self::definition();
        self::ownedRecords();
        $entries = Catalog::forDefinition(self::DEF)?->entries();

        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);

        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertEquals($entries, Catalog::forDefinition(self::DEF)?->entries(), 'the catalog lists the source, whatever the mapping');
    }

    public function test_changeMapping_sameMapping_isSame(): void
    {
        $def = self::definition();
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
        self::ownedRecords();
        $before = TableDb::$tables;

        $this->assertSame('SAME', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
        $this->assertSame($before, TableDb::$tables, 'the versions stay true');

        // the form of a mapping the source gave, saved unchanged, leaves it the source's
        $plain = self::definition([], self::SIBLING);
        $this->assertSame('CHANGED', Service::resetMapping($plain, AuthGetUid())->code);
        $fresh = Definition::fresh(self::SIBLING) ?? throw new \LogicException('No definition');
        $this->assertSame('SAME', Service::changeMapping($fresh, $fresh->mapping(), null, AuthGetUid(), Service::mappingHash($fresh))->code);
        $this->assertFalse(Definition::fresh(self::SIBLING)?->isMappingEdited());
    }

    /** the id column is saved with the mapping and goes with it: the source's mapping has none */
    public function test_changeMapping_idColumn_storedAndResetClearsIt(): void
    {
        $def   = self::definition();
        $byId  = new Mapping(self::editedMapping()->rows, [], 'update/insert', idColumn: 'Item ID (unpacked_id.....)');

        $this->assertSame('CHANGED', Service::changeMapping($def, $byId, null, AuthGetUid(), Service::mappingHash($def))->code);
        $this->assertSame('Item ID (unpacked_id.....)', self::stored(self::DEF)['id_column']);
        $this->assertEquals($byId, Definition::fresh(self::DEF)?->mapping());

        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertSame('', self::stored(self::DEF)['id_column'] ?? '');
    }

    /** how a found item is updated is saved with the mapping and goes with it: the source's mapping has none */
    public function test_changeMapping_updateMode_storedAndResetClearsIt(): void
    {
        $def       = self::definition();
        $overwrite = new Mapping(self::editedMapping()->rows, ['relation........'], 'update/insert', updateMode: 'overwrite');

        $this->assertSame('CHANGED', Service::changeMapping($def, $overwrite, null, AuthGetUid(), Service::mappingHash($def))->code);
        $this->assertSame('overwrite', self::stored(self::DEF)['update_mode']);
        $this->assertEquals($overwrite, Definition::fresh(self::DEF)?->mapping());

        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertSame('', self::stored(self::DEF)['update_mode'] ?? '');
    }

    public function test_changeMapping_staleHash_isStale(): void
    {
        $def  = self::definition();
        $hash = Service::mappingHash($def);
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid(), $hash)->code);
        $before = TableDb::$tables;

        $other = self::editedMapping('update/insert');
        $this->assertSame('STALE', Service::changeMapping($def, $other, null, AuthGetUid(), $hash)->code, 'the form would undo the change saved meanwhile');
        $this->assertSame($before, TableDb::$tables);

        $fresh = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        $this->assertSame('CHANGED', Service::changeMapping($fresh, $other, null, AuthGetUid(), Service::mappingHash($fresh))->code);
    }

    public function test_changeMapping_problems_areRefusedWithTheirCodes(): void
    {
        $def    = self::definition();
        $before = TableDb::$tables;
        $bad    = new Mapping([
            ['to' => 'text...........9', 't' => 'copyfield', 'p' => ['field2copy' => 'key']],
            ['to' => 'headline........', 't' => 'copyfield', 'p' => ['field2copy' => 'title']],
            ['to' => 'headline........', 't' => 'exactvalues', 'p' => ['new_content' => 'x']],
        ]);

        $r = Service::changeMapping($def, $bad, null, AuthGetUid());

        $this->assertSame('MAPPING', $r->code);
        $this->assertSame(['UNKNOWN_FIELD', 'DUPLICATE_TARGET', 'NO_KEY'], Mapping::splitProblems($r->detail));
        $this->assertStringContainsString('text...........9', (string) $r->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    /** a run in the way would record versions read with the old mapping after they were dropped */
    public function test_changeMapping_runInTheWay_isBusy(): void
    {
        $def = self::definition();
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::ownedRecords();
        $before = TableDb::$tables;

        $this->assertEquals(new ChangeResult('BUSY', 'running'), Service::changeMapping($def, self::editedMapping(), null, AuthGetUid()));
        $this->assertSame($before, TableDb::$tables);

        self::storedSet($run, 'state', 'error');
        $before = TableDb::$tables;
        $this->assertEquals(new ChangeResult('BUSY', 'error'), Service::changeMapping($def, self::editedMapping(), null, AuthGetUid()), 'a stopped run would go on with the old mapping too');
        $this->assertSame($before, TableDb::$tables);

        Service::end($run, AuthGetUid());
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
        $this->assertNull(StreamState::forDefinition(self::DEF));
    }

    public function test_changeMapping_whoMayNotManage_isForbidden(): void
    {
        $def = self::definition();
        self::perms(PS_EDIT_ALL_ITEMS . PS_EDIT, PS_FEEDING);
        $before = TableDb::$tables;

        $r = Service::changeMapping($def, self::editedMapping(), null, AuthGetUid());

        $this->assertSame('FORBIDDEN', $r->code);
        $this->assertSame('Only a user who manages the feeding of the slice may change its imports.', $r->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    /** the settings decide where the keys go, and the expressions of the mapping read the source's data */
    public function test_changeMapping_keyedSource_nonSuperadmin_isKeys(): void
    {
        $def = self::definition();
        \ServiceSource::$credentials = [['vendor' => 'csu', 'context' => '']];
        $before = TableDb::$tables;

        $this->assertSame('KEYS', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
        $this->assertSame($before, TableDb::$tables);

        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
    }

    public function test_changeMapping_restrictedSource_nonSuperadmin_isRestricted(): void
    {
        $dir = __DIR__ . '/fixtures/keys';
        Registry::setCustomRootForTests(dirname($dir), $dir);
        Registry::sources();
        \RestrictedSource::$fail = null;
        $def    = self::definition(['source' => 'custom:restricted']);
        $before = TableDb::$tables;

        $this->assertSame('RESTRICTED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
        $this->assertSame($before, TableDb::$tables);

        $GLOBALS['r_superuser'] = [AA_ID => true];
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
    }

    public function test_changeMapping_definitionOfAnotherSlice_isRefused(): void
    {
        self::definition();
        $posing = new Definition();
        $posing->setNew(self::DEF, self::OTHER, 'prices');
        self::perms(PS_FEEDING, PS_FEEDING);
        $before = TableDb::$tables;

        $this->assertSame('NOT_OF_SLICE', Service::changeMapping($posing, self::editedMapping(), null, AuthGetUid())->code);
        $this->assertSame($before, TableDb::$tables);
    }

    /** a run works with its own copy of the mapping, whatever is saved later */
    public function test_changeMapping_openRunKeepsItsSnapshot(): void
    {
        $def  = self::definition();
        $run  = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        $copy = self::stored($run)['snapshot'];
        $hash = Service::mappingHash(Run::get($run) ?? throw new \LogicException('No run'));
        $this->assertSame(Service::mappingHash($def), $hash);

        $this->assertSame('BUSY', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
        $this->assertSame($copy, self::stored($run)['snapshot']);

        Service::end($run, AuthGetUid());
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);

        $this->assertSame($copy, self::stored($run)['snapshot']);
        $this->assertSame($hash, Service::mappingHash(Run::get($run) ?? throw new \LogicException('No run')));
        $this->assertNotSame($hash, Service::mappingHash(Definition::fresh(self::DEF) ?? throw new \LogicException('No definition')));
    }

    public function test_resetMapping_clearsTheEditedMark(): void
    {
        $def = self::definition();
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);

        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);

        $this->assertSame((new \ServiceSource())->defaultMapping()->toJson(), self::stored(self::DEF)['mapping']);
        $this->assertSame('', self::stored(self::DEF)['mapping_edited'] ?? '');
        $this->assertFalse(Definition::fresh(self::DEF)?->isMappingEdited());
    }

    /** a mapping edited back to what the source gives is still edited - the reset must take the mark, and
     *  only the mark: the stream state was read with this mapping, and a run in the way does not matter */
    public function test_resetMapping_mappingEditedBackToTheDefault_onlyClearsTheMark(): void
    {
        $def     = self::definition();
        $default = (new \ServiceSource())->defaultMapping();
        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
        $this->assertSame('CHANGED', Service::changeMapping($def, $default, null, AuthGetUid())->code);
        $this->assertSame('1', self::stored(self::DEF)['mapping_edited']);
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::ownedRecords();

        $this->assertEquals(new ChangeResult('CHANGED', 'MARK_ONLY'), Service::resetMapping($def, AuthGetUid()));

        $this->assertNotNull(StreamState::forDefinition(self::DEF), 'the versions stay true');
        $this->assertSame('running', self::stored((string) $run)['state']);
        $this->assertSame('', self::stored(self::DEF)['mapping_edited'] ?? '');
        $this->assertSame($default->toJson(), self::stored(self::DEF)['mapping']);
        $this->assertSame('SAME', Service::resetMapping($def, AuthGetUid())->code);
    }

    /** a run started before a property existed must not look like one of another mapping */
    public function test_mappingHash_snapshotWithoutAProperty_readsItAsEmpty(): void
    {
        $def      = self::definition();
        $run      = self::importRun();
        $snapshot = json_decode(self::stored($run)['snapshot'], true);
        $this->assertSame('', $snapshot['filter']);
        unset($snapshot['filter']);
        self::storedSet($run, 'snapshot', json_encode($snapshot, JSON_THROW_ON_ERROR));

        $this->assertSame(Service::mappingHash($def), Service::mappingHash(Run::get($run) ?? throw new \LogicException('No run')));
    }

    /** a run started before the item id could be the key holds no id column - its mapping is the same one */
    public function test_mappingHash_snapshotWithoutIdColumn_readsEmpty(): void
    {
        $def      = self::definition();
        $run      = self::importRun();
        $snapshot = json_decode(self::stored($run)['snapshot'], true);
        $this->assertSame('', $snapshot['id_column']);
        unset($snapshot['id_column']);
        self::storedSet($run, 'snapshot', json_encode($snapshot, JSON_THROW_ON_ERROR));

        $this->assertSame(Service::mappingHash($def), Service::mappingHash(Run::get($run) ?? throw new \LogicException('No run')));
        $this->assertSame('', Definition::mappingOf($snapshot)->idColumn);
    }

    public function test_mappingHash_changesWithIdColumn(): void
    {
        $this->assertContains('id_column', Definition::MAPPING_PROPS, 'saved, reset and compared with the mapping');
        $keyless = ['key_fields' => '[]', 'store_mode' => 'update/insert'];
        $this->assertNotSame(Service::mappingHash(self::unsaved($keyless)), Service::mappingHash(self::unsaved($keyless + ['id_column' => 'Item ID'])));
        $this->assertNotSame(Service::mappingHash(self::unsaved(['id_column' => 'Item ID'])), Service::mappingHash(self::unsaved(['id_column' => 'Item id'])));
    }

    /** a run started before the update mode existed holds none - its mapping is the same one, updating as before */
    public function test_mappingHash_snapshotWithoutUpdateMode_readsEmpty(): void
    {
        $def      = self::definition();
        $run      = self::importRun();
        $snapshot = json_decode(self::stored($run)['snapshot'], true);
        $this->assertSame('', $snapshot['update_mode']);
        unset($snapshot['update_mode']);
        self::storedSet($run, 'snapshot', json_encode($snapshot, JSON_THROW_ON_ERROR));

        $this->assertSame(Service::mappingHash($def), Service::mappingHash(Run::get($run) ?? throw new \LogicException('No run')));
        $this->assertSame('', Definition::mappingOf($snapshot)->updateMode);
    }

    /** a run started before the silent switch existed holds none - its mapping is the same one, storing as before */
    public function test_mappingHash_snapshotWithoutSilent_readsOff(): void
    {
        $def      = self::definition();
        $run      = self::importRun();
        $snapshot = json_decode(self::stored($run)['snapshot'], true);
        $this->assertSame('', $snapshot['silent']);
        unset($snapshot['silent']);
        self::storedSet($run, 'snapshot', json_encode($snapshot, JSON_THROW_ON_ERROR));

        $this->assertSame(Service::mappingHash($def), Service::mappingHash(Run::get($run) ?? throw new \LogicException('No run')));
        $this->assertFalse(Definition::mappingOf($snapshot)->silent);
    }

    public function test_mappingHash_changesWithSilent(): void
    {
        $this->assertContains('silent', Definition::MAPPING_PROPS, 'saved, reset and compared with the mapping');
        $this->assertNotSame(Service::mappingHash(self::unsaved([])), Service::mappingHash(self::unsaved(['silent' => '1'])));
    }

    /** the silent switch is saved with the mapping and goes with it: the source's mapping has none */
    public function test_changeMapping_silent_storedAndResetClearsIt(): void
    {
        $def    = self::definition();
        $silent = new Mapping(self::editedMapping()->rows, ['relation........'], 'update/insert', silent: true);

        $this->assertSame('CHANGED', Service::changeMapping($def, $silent, null, AuthGetUid(), Service::mappingHash($def))->code);
        $this->assertSame('1', self::stored(self::DEF)['silent']);
        $this->assertEquals($silent, Definition::fresh(self::DEF)?->mapping());

        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertSame('', self::stored(self::DEF)['silent'] ?? '');
    }

    public function test_mappingHash_changesWithUpdateMode(): void
    {
        $this->assertContains('update_mode', Definition::MAPPING_PROPS, 'saved, reset and compared with the mapping');
        $this->assertNotSame(Service::mappingHash(self::unsaved([])), Service::mappingHash(self::unsaved(['update_mode' => 'add'])));
        $this->assertNotSame(Service::mappingHash(self::unsaved(['update_mode' => 'add'])), Service::mappingHash(self::unsaved(['update_mode' => 'overwrite'])));
    }

    public function test_mappingHash_changesWithAnyMappingProperty(): void
    {
        $hash = Service::mappingHash(self::unsaved([]));
        $this->assertSame($hash, Service::mappingHash(self::unsaved([])));
        $this->assertSame($hash, Service::mappingHash(self::unsaved(['settings' => '{"territory":"sk"}', 'enabled' => '', 'mapping_edited' => '1'])), 'only the mapping counts');
        foreach (Definition::MAPPING_PROPS as $property) {
            $this->assertNotSame($hash, Service::mappingHash(self::unsaved([$property => 'x'])), $property);
        }
        // free text next to free text: where one ends must tell
        $this->assertNotSame(Service::mappingHash(self::unsaved(['after_stream' => 'a'])), Service::mappingHash(self::unsaved(['filter' => 'a'])));
    }

    // ------------------------------------------------------------ key bins

    public function test_changeMapping_storesKeyBins(): void
    {
        $def  = self::definition();
        $bins = AA_BIN_ALL & ~AA_BIN_TRASH;

        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), $bins, AuthGetUid(), Service::mappingHash($def))->code);

        $this->assertSame((string) $bins, self::stored(self::DEF)['key_bins']);
        $this->assertSame($bins, Definition::fresh(self::DEF)?->keyBins());
        self::ownedRecords();
        $before = TableDb::$tables;
        $this->assertSame('SAME', Service::changeMapping($def, self::editedMapping(), $bins, AuthGetUid())->code);
        $this->assertSame($before, TableDb::$tables);

        // where the key looks decides which item it updates, as the mapping does
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code, 'only the bins changed');
        $this->assertSame('', self::stored(self::DEF)['key_bins'] ?? '');
        $this->assertNull(Definition::fresh(self::DEF)?->keyBins());
        $this->assertNull(StreamState::forDefinition(self::DEF));
    }

    public function test_changeMapping_keyBinsOutOfRange_isRefused(): void
    {
        $def    = self::definition();
        $before = TableDb::$tables;

        foreach ([0, AA_BIN_ALL + 1, -1] as $bins) {
            $r = Service::changeMapping($def, self::editedMapping(), $bins, AuthGetUid());
            $this->assertSame(['MAPPING', ['KEY_BINS']], [$r->code, Mapping::splitProblems($r->detail)], "bins $bins");
        }
        $this->assertSame($before, TableDb::$tables);
        foreach ([AA_BIN_ACTIVE, AA_BIN_ALL] as $bins) {
            $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), $bins, AuthGetUid())->code, "bins $bins");
            $this->assertSame((string) $bins, self::stored(self::DEF)['key_bins']);
        }
    }

    public function test_resetMapping_clearsKeyBins(): void
    {
        $def = self::definition();
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), AA_BIN_ALL, AuthGetUid())->code);
        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertSame('', self::stored(self::DEF)['key_bins'] ?? '');

        // bins stored by code next to the source's mapping, no mark: the reset must still see them
        self::storedSet(self::DEF, 'key_bins', (string) AA_BIN_ALL);
        $this->assertFalse(Definition::fresh(self::DEF)?->isMappingEdited());
        self::ownedRecords();

        $this->assertSame('CHANGED', Service::resetMapping($def, AuthGetUid())->code);

        $this->assertSame('', self::stored(self::DEF)['key_bins'] ?? '');
        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertSame('SAME', Service::resetMapping($def, AuthGetUid())->code);
    }

    public function test_mappingHash_changesWithKeyBins(): void
    {
        $hash = Service::mappingHash(self::unsaved([]));
        $this->assertSame($hash, Service::mappingHash(self::unsaved(['key_bins' => ''])));
        $this->assertNotSame($hash, Service::mappingHash(self::unsaved(['key_bins' => (string) AA_BIN_ALL])));

        // a run started before the bins existed has the source's bins - as '' says
        $def      = self::definition();
        $run      = self::importRun();
        $snapshot = json_decode(self::stored($run)['snapshot'], true);
        $this->assertSame('', $snapshot['key_bins']);
        unset($snapshot['key_bins']);
        self::storedSet($run, 'snapshot', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->assertSame(Service::mappingHash($def), Service::mappingHash(Run::get($run) ?? throw new \LogicException('No run')));
    }

    /** new settings keep the bins with the mapping edited by hand; the source's mapping comes with its bins */
    public function test_changeSettings_keyBins_keptWithTheEditedMappingOnly(): void
    {
        $def = self::definition(['settings' => '{"territory":"cz"}']);
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), AA_BIN_ALL, AuthGetUid())->code);

        $this->assertEquals(new ChangeResult('CHANGED', 'MAPPING_KEPT'), Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid()));
        $this->assertSame((string) AA_BIN_ALL, self::stored(self::DEF)['key_bins']);

        self::storedSet(self::DEF, 'mapping_edited', '');
        $this->assertEquals(new ChangeResult('CHANGED'), Service::changeSettings($def, self::SOURCE, ['territory' => 'cz'], AuthGetUid()));
        $this->assertSame('', self::stored(self::DEF)['key_bins'] ?? '');
    }

    // ------------------------------------------------------------ changeSettings() of a mapping edited by hand

    public function test_changeSettings_editedMapping_sameSource_keepsIt(): void
    {
        $def = self::definition(['settings' => '{"territory":"cz"}']);
        $this->assertSame('CHANGED', Service::changeMapping($def, self::editedMapping(), null, AuthGetUid())->code);
        $run = Service::start($def, 'run', [], 'manual', AuthGetUid())->runId;
        self::ownedRecords();

        $r = Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid());

        $this->assertEquals(new ChangeResult('CHANGED', 'MAPPING_KEPT'), $r);
        $stored = self::stored(self::DEF);
        $this->assertSame([self::editedMapping()->toJson(), '1', '{"territory":"sk"}'], [$stored['mapping'], $stored['mapping_edited'], $stored['settings']]);
        $this->assertSame('ended', self::stored($run)['state'], 'new settings end the run as before');
        $this->assertNull(StreamState::forDefinition(self::DEF));
        $this->assertNull(Catalog::forDefinition(self::DEF));
    }

    /** new settings may take the field the mapping fills away - a mapping that refuses every start is not stored */
    public function test_changeSettings_editedMapping_unreadable_pointsToTheReset(): void
    {
        $def = self::definition(['settings' => '{"territory":"cz"}', 'mapping' => '{not json', 'mapping_edited' => '1']);
        $before = TableDb::$tables;

        $r = Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid());

        $this->assertSame('DEFINITION', $r->code);
        $this->assertSame('The stored mapping of the import cannot be read. Reset it on the tab Mapping to fields.', $r->refusal());
        $this->assertSame($before, TableDb::$tables);
    }

    public function test_changeSettings_editedMapping_thatNoLongerFits_isRefused(): void
    {
        $def = self::definition([
            'settings'       => '{"territory":"cz"}',
            'mapping'        => '{"rows":[{"to":"text...........9","t":"copyfield","p":{"field2copy":"key"}}]}',
            'key_fields'     => '["text...........9"]',
            'mapping_edited' => '1',
        ]);
        $before = TableDb::$tables;

        $r = Service::changeSettings($def, self::SOURCE, ['territory' => 'sk'], AuthGetUid());

        $this->assertSame('MAPPING', $r->code);
        $this->assertSame(['UNKNOWN_FIELD'], Mapping::splitProblems($r->detail));
        $this->assertSame($before, TableDb::$tables, 'the default mapping, which fits, is not taken either');
    }

    public function test_changeSettings_editedMapping_otherSource_takesTheDefault(): void
    {
        $def = self::definition(['source' => 'custom:gone', 'mapping_edited' => '1']);

        $r = Service::changeSettings($def, self::SOURCE, ['territory' => 'cz'], AuthGetUid());

        $this->assertEquals(new ChangeResult('CHANGED'), $r);
        $this->assertSame((new \ServiceSource())->defaultMapping()->toJson(), self::stored(self::DEF)['mapping']);
        $this->assertSame('', self::stored(self::DEF)['mapping_edited'] ?? '');
    }

    // ------------------------------------------------------------ an editor of the items: his CSV import

    public function test_changeMapping_editorPostsAnExpression_isRefused(): void
    {
        $def = self::csvDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $before = TableDb::$tables;
        $expr   = new Mapping([['to' => 'relation........', 't' => 'value', 'p' => ['new_flag' => 'h', 'new_content' => '{index:key}']]], ['relation........']);
        $valid  = new Mapping([['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']]], ['relation........'], 'update', validate: ['{ids:x}']);

        $r = Service::changeMapping($def, $expr, null, AuthGetUid(), Service::mappingHash($def));

        $this->assertSame('EXPRESSION', $r->code);
        $this->assertSame(Definition::refusal('EXPRESSION'), $r->refusal());
        $this->assertSame('EXPRESSION', Service::changeMapping($def, $valid, null, AuthGetUid())->code, 'a validation is an expression too');
        $this->assertSame($before, TableDb::$tables, 'nothing stored');

        $columns = new Mapping([['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key', 'new_flag' => 'h']], ['to' => 'text...........1', 't' => 'exactvalues', 'p' => ['new_content' => 'x']]], [], 'insert', updateMode: 'overwrite', silent: true);
        $this->assertSame('CHANGED', Service::changeMapping($def, $columns, null, AuthGetUid())->code, 'columns and fixed texts he may');
        $this->assertSame($columns->toJson(), self::stored(self::DEF)['mapping']);
    }

    public function test_changeMapping_feedingAdmin_mayWriteExpressions(): void
    {
        $def = self::csvDefinition();
        self::perms(PS_FEEDING, '');
        $expr = new Mapping([['to' => 'relation........', 't' => 'value', 'p' => ['new_flag' => 'h', 'new_content' => '{index:key}']]], ['relation........'], filter: '{index:key}');

        $this->assertSame('CHANGED', Service::changeMapping($def, $expr, null, AuthGetUid())->code);
        $this->assertSame('{index:key}', self::stored(self::DEF)['filter']);

        // the editor may still upload into it, not change it
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $this->assertSame('EXPRESSION', Service::changeBasics($def, 'renamed', null, AuthGetUid())->code);
        $this->assertSame('EXPRESSION', Service::changeMapping($def, new Mapping([], [], 'insert'), null, AuthGetUid())->code, 'nor drop the expressions');
    }

    /** only whoever manages the feeding of the slice maps the passwords of readers - an editor neither adds nor keeps one */
    public function test_changeMapping_password_onlyTheFeedingAdmin(): void
    {
        self::withPassword();
        $def      = self::csvDefinition();
        $password = new Mapping([['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']], ['to' => 'password........', 't' => 'copyfield', 'p' => ['field2copy' => 'Heslo']]], ['relation........']);
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $before = TableDb::$tables;

        $r = Service::changeMapping($def, $password, null, AuthGetUid());

        $this->assertSame('MAPPING', $r->code);
        $this->assertSame(['PROTECTED_FIELD'], Mapping::splitProblems($r->detail));
        $this->assertSame($before, TableDb::$tables, 'nothing stored');

        self::perms(PS_FEEDING, '');
        $this->assertSame('CHANGED', Service::changeMapping($def, $password, null, AuthGetUid())->code);
        $this->assertSame($password->toJson(), self::stored(self::DEF)['mapping']);
        $fixed = new Mapping([['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']], ['to' => 'password........', 't' => 'exactvalues', 'p' => ['new_content' => 'heslo']]], ['relation........']);
        $this->assertSame(['PASSWORD_ROW'], Mapping::splitProblems(Service::changeMapping($def, $fixed, null, AuthGetUid())->detail), 'a column only');

        // the import of passwords is the admin's: an editor neither changes it nor runs it
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $this->assertSame('READER_PASSWORD', Service::changeMapping($def, $password, null, AuthGetUid())->code);
        $this->assertSame('READER_PASSWORD', Service::changeBasics($def, 'renamed', null, AuthGetUid())->code);
        $this->assertSame('READER_PASSWORD', Definition::fresh(self::DEF)?->manageRefusal(AuthGetUid()));
        $this->assertStringContainsString('passwords of readers', Definition::refusal('READER_PASSWORD'));
    }

    /** a file for the import of passwords, from an editor, is refused before it is stored - in words that
     *  say why, not as a broken definition; whoever manages the feeding uploads it */
    public function test_upload_passwordMapping_editorRefusedBeforeTheFileIsStored(): void
    {
        self::withPassword();
        $def = self::uploadDefinition(['mapping' => self::PASSWORD_MAPPING]);
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $this->assertSame(['invalid', 'READER_PASSWORD'], self::codeOf(Service::startUpload($def, [], AuthGetUid(), 'a;b')));
        $this->assertSame('READER_PASSWORD', self::stage($def, 'a;b')->code);
        $this->assertSame([], self::storedFiles());
        $this->assertSame([], self::runIds());
        $this->assertSame('', self::stored(self::DEF)['upload'] ?? '');

        self::perms(PS_EDIT_ALL_ITEMS . PS_FEEDING, '');
        $this->assertSame('CHANGED', self::stage($def, 'a;b')->code);
    }

    /** a file the admin staged is not run by an editor: refused, the file goes on waiting */
    public function test_startStaged_passwordMapping_editorRefused(): void
    {
        self::withPassword();
        $def = self::uploadDefinition(['mapping' => self::PASSWORD_MAPPING]);
        self::perms(PS_EDIT_ALL_ITEMS . PS_FEEDING, '');
        $staged = self::staged($def);
        self::perms(PS_EDIT_ALL_ITEMS, '');

        foreach ([true, false] as $dry) {
            $this->assertSame(['invalid', 'READER_PASSWORD'], self::codeOf(Service::startStaged($def, $dry, AuthGetUid())));
        }
        $this->assertSame($staged, self::stored(self::DEF)['upload']);
        $this->assertCount(1, self::runIds(), 'only the check of the admin');
    }

    /** a check reads the source only - a mapping that does not fit the slice yet is no reason to refuse it */
    public function test_start_check_mappingProblems_doNotRefuse(): void
    {
        $def = self::definition(['mapping' => '{"rows":[{"to":"text...........9","t":"copyfield","p":{"field2copy":"key"}}]}', 'key_fields' => '["text...........9"]']);

        $this->assertSame(['invalid', 'DEFINITION'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())), 'a run is');
        $check = Service::start($def, 'check', [], 'manual', AuthGetUid());
        $this->assertSame('queued', $check->code);
        self::finish($check->runId);
        $this->assertSame([Run::DONE, ''], [self::stored($check->runId)['state'], self::stored($check->runId)['error_code'] ?? ''], 'nor its steps');
    }

    public function test_addCsvImport_editor_createsOne(): void
    {
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $r = Service::addCsvImport(strtoupper(self::SLICE), AuthGetUid());

        $this->assertSame('CHANGED', $r->code);
        $def = Definition::fresh($r->detail);
        $this->assertNotNull($def);
        $this->assertSame(self::SLICE, strtolower((string) $def->getOwnerId()));
        $this->assertSame(['Import CSV', 'core:csvfile', false], [(string) $def->getName(), $def->sourceType(), $def->isEnabled()]);
        $this->assertSame((new Mapping([]))->toJson(), $def->mapping()->toJson());
        $this->assertNull($def->manageRefusal(AuthGetUid()), 'his to set up');
        $this->assertSame([], self::runIds());
    }

    public function test_addCsvImport_nameTaken_takesTheNext(): void
    {
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $first  = Service::addCsvImport(self::SLICE, AuthGetUid());
        $second = Service::addCsvImport(self::SLICE, AuthGetUid());
        Service::changeBasics(Definition::fresh($first->detail) ?? throw new \LogicException('none'), 'Import CSV 3', null, AuthGetUid());
        $third  = Service::addCsvImport(self::SLICE, AuthGetUid());

        $this->assertSame('Import CSV 2', (string) Definition::fresh($second->detail)?->getName());
        $this->assertSame('Import CSV', (string) Definition::fresh($third->detail)?->getName(), 'the first free one');
        $this->assertCount(3, array_unique([$first->detail, $second->detail, $third->detail]));
    }

    /** the names taken are read once: only the name picked is asked for */
    public function test_addCsvImport_manyTaken_asksOnlyThePickedName(): void
    {
        self::perms(PS_EDIT_ALL_ITEMS, '');
        for ($i = 0; $i < 4; $i++) {
            Service::addCsvImport(self::SLICE, AuthGetUid());
        }
        TableDb::$log = [];

        $fifth = Service::addCsvImport(self::SLICE, AuthGetUid());

        $this->assertSame('Import CSV 5', (string) Definition::fresh($fifth->detail)?->getName());
        $asked = array_filter(TableDb::$log, static fn(string $sql): bool => str_starts_with($sql, 'SELECT') && str_contains($sql, "'aa_name'") && !str_contains($sql, 'object_id IN'));
        $this->assertCount(1, $asked, 'nameRefusal() of "Import CSV 5" alone');
    }

    /** two users adding one at once would both find the same name free: the name is chosen and stored
     *  while the row of the slice is locked */
    public function test_addCsvImport_choosesTheNameUnderTheLockOfTheSlice(): void
    {
        self::perms(PS_EDIT_ALL_ITEMS, '');
        TableDb::$log = [];

        $this->assertSame('CHANGED', Service::addCsvImport(self::SLICE, AuthGetUid())->code);

        $lock  = array_keys(array_filter(TableDb::$log, static fn(string $q): bool => str_starts_with($q, 'SELECT id FROM `module`') && str_ends_with($q, 'FOR UPDATE')));
        $named = array_keys(array_filter(TableDb::$log, static fn(string $q): bool => str_contains($q, "'aa_name'")));
        $writes = array_keys(array_filter(TableDb::$log, static fn(string $q): bool => (bool) preg_match('/^(INSERT|REPLACE)\b/', $q)));
        $this->assertCount(1, $lock);
        $this->assertSame(['BEGIN'], array_values(array_intersect(array_slice(TableDb::$log, 0, $lock[0]), ['BEGIN', 'COMMIT'])), 'inside one transaction');
        $this->assertLessThan(min($named), $lock[0], 'before the name is looked for');
        $this->assertLessThan(min($writes), $lock[0], 'and stored');
        $this->assertNotContains('COMMIT', array_slice(TableDb::$log, $lock[0], max($writes) - $lock[0]), 'till it is stored');
        $this->assertStringContainsString(strtoupper(self::SLICE), strtoupper(TableDb::$log[$lock[0]]));
    }

    public function test_addCsvImport_withoutUploadRight_isForbidden(): void
    {
        self::perms(PS_EDIT_SELF_ITEMS, PS_EDIT_ALL_ITEMS);
        $before = TableDb::$tables;

        $this->assertSame('FORBIDDEN', Service::addCsvImport(self::SLICE, AuthGetUid())->code);
        $this->assertSame('FORBIDDEN', Service::addCsvImport(self::SLICE, 'uid-other')->code, 'another user');
        $this->assertSame($before, TableDb::$tables);
    }

    /** a file starts his run; a start without one - by hand or planned - is not his */
    public function test_start_editor_manualStartOfHisImport_isForbidden(): void
    {
        $def = self::csvDefinition(['enabled' => '1']);
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::start($def, 'run', [], 'manual', AuthGetUid())));
        $this->assertSame(['invalid', 'NEEDS_FILE'], self::codeOf(Service::start($def, 'run', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame(['invalid', 'MODE'], self::codeOf(Service::start($def, 'baseline', [], 'plan:' . self::TASK, AuthGetUid())));
        $this->assertSame(['invalid', 'FORBIDDEN'], self::codeOf(Service::start(self::definition([], self::SIBLING), 'run', [], 'manual', AuthGetUid())), 'nor of another import');
        $this->assertSame([], self::runIds());
    }

    public function test_resetMapping_editor_csvImport_isByHand(): void
    {
        $def = self::csvDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $before = TableDb::$tables;

        $this->assertSame('BY_HAND', Service::resetMapping($def, AuthGetUid())->code);
        $this->assertSame($before, TableDb::$tables);
    }

    /** "Enabled" is for the planned tasks, which are the feeding right's */
    public function test_changeBasics_editorSwitchesEnabled_isForbidden(): void
    {
        $def = self::csvDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');
        $before = TableDb::$tables;

        $this->assertSame('FORBIDDEN', Service::changeBasics($def, null, true, AuthGetUid())->code);
        $this->assertSame('FORBIDDEN', Service::changeBasics($def, 'renamed', false, AuthGetUid())->code, 'not even unchanged');
        $this->assertSame($before, TableDb::$tables);

        self::perms(PS_FEEDING, '');
        $this->assertSame('CHANGED', Service::changeBasics($def, null, true, AuthGetUid())->code);
    }

    public function test_changeBasics_editorRenames_mayDo(): void
    {
        $def = self::csvDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $this->assertSame('CHANGED', Service::changeBasics($def, 'Prices from Excel', null, AuthGetUid())->code);
        $this->assertSame('Prices from Excel', (string) Definition::fresh(self::DEF)?->getName());
        $this->assertFalse(Definition::fresh(self::DEF)?->isEnabled());
    }

    /** the settings of his source he may change, to another source only one he could manage */
    public function test_changeSettings_editor_onlyToAnUploadableSource(): void
    {
        $def = self::csvDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $this->assertSame('FORBIDDEN', Service::changeSettings($def, self::SOURCE, [], AuthGetUid())->code);
        $this->assertSame('FORBIDDEN', Service::changeSettings($def, 'core:ctk', [], AuthGetUid())->code);
        $this->assertSame('CHANGED', Service::changeSettings($def, 'core:csvfile', ['delimiter' => ';'], AuthGetUid())->code);
        $this->assertSame('{"delimiter":";"}', self::stored(self::DEF)['settings']);
        $this->assertSame('core:csvfile', self::stored(self::DEF)['source']);
    }

    /** adding from a catalog runs the source - the feeding right's, as a start from the network */
    public function test_adopt_editor_isForbidden(): void
    {
        $def = self::csvDefinition();
        self::perms(PS_EDIT_ALL_ITEMS, '');

        $this->assertSame('FORBIDDEN', Service::adopt($def, 'a', AuthGetUid())->code);
    }

    // ------------------------------------------------------------ helpers

    /** a changed run of $def started and stepped to its end */
    private static function changedRun(Definition $def): void
    {
        $r = Service::start($def, 'changed', [], 'manual', AuthGetUid());
        self::assertSame('queued', $r->code);
        for ($steps = 0; self::queue() && ($steps < 10); $steps++) {
            self::runQueued();
        }
        self::assertSame('done', self::stored($r->runId)['state']);
    }

    /** a stored definition over FileSource, a source fed by an uploaded file
     *  @param array<string, string> $props */
    private static function uploadDefinition(array $props = []): Definition
    {
        $dir = __DIR__ . '/fixtures/upload';
        Registry::setCustomRootForTests(dirname($dir), $dir);
        Registry::sources();   // loads the source, whose statics the tests set
        \FileSource::$maxBytes = 100;
        return self::definition($props + ['source' => self::UPLOAD_SOURCE]);
    }

    /** runs $change once, at the locking read of DEF */
    private static function onDefinitionLock(\Closure $change): void
    {
        $before          = TableDb::$answer;
        TableDb::$answer = static function (string $sql) use ($before, $change): ?array {
            if (str_contains($sql, self::DEF) && str_ends_with($sql, ' FOR UPDATE')) {
                TableDb::$answer = $before;
                $change();
            }
            return ($before === null) ? null : $before($sql);
        };
    }

    /** a start of $def as startUpload() makes it once the file is stored - PHP moves no file a test hands it
     *  @param array<string, mixed> $opt */
    private static function upload(Definition $def, string $mode = 'run', array $opt = []): StartResult
    {
        $name = ImportFile::newName();
        file_put_contents(ImportFile::dirOf(self::SLICE) . '/' . $name, 'a;b');
        return Service::startStored($def, $name, AuthGetUid(), $mode, $opt);
    }

    /** $text staged in $def as pasted text - PHP moves no file a test hands it */
    private static function stage(Definition $def, string $text): ChangeResult
    {
        $GLOBALS['mgettext_lang'] = 'en-utf8';   // Files names the file in the charset of the language
        return Service::stageUpload($def, [], AuthGetUid(), $text);
    }

    /** @return string the name of the file staged in $def, its check finished - out of the way */
    private static function staged(Definition $def): string
    {
        $r = self::stage($def, 'a;b');
        self::assertSame('CHANGED', $r->code);
        self::finish($r->runId);
        return self::stored(self::DEF)['upload'];
    }

    /** the steps of run $runId, as the queue takes them, till it is no longer running */
    private static function finish(string $runId): void
    {
        for ($steps = 0; (self::stored($runId)['state'] === Run::RUNNING) && self::queue() && ($steps < 10); $steps++) {
            self::runQueued();
        }
        self::assertNotSame(Run::RUNNING, self::stored($runId)['state']);
    }

    /** @param array<string, mixed> $set  @return array<string, mixed> an entry of $_FILES */
    private static function file(array $set = []): array
    {
        return $set + ['name' => 'zpravy.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/php-upload', 'error' => UPLOAD_ERR_OK, 'size' => 3];
    }

    /** @return list<string> the import files in the upload directory of SLICE */
    private static function storedFiles(): array
    {
        return glob(ImportFile::dirOf(self::SLICE) . '/' . ImportFile::PREFIX . '_*') ?: [];
    }

    /** @param array<string, string> $props  a stored import of an uploaded CSV file, its mapping of a column, switched off */
    private static function csvDefinition(array $props = []): Definition
    {
        return self::definition($props + ['source' => 'core:csvfile', 'enabled' => '']);
    }

    /** @param array<string, string> $props  a stored definition over ServiceSource */
    private static function definition(array $props = [], string $id = self::DEF, string $slice = self::SLICE): Definition
    {
        $def = new Definition();
        $def->setNew($id, $slice, 'prices ' . $id);
        $props += [
            'source'     => self::SOURCE,
            'mapping'    => self::NO_PARAM_MAPPING,
            'key_fields' => '["relation........"]',
            'store_mode' => 'update/insert',
            'enabled'    => '1',
        ];
        foreach ($props as $property => $value) {
            $def->setProperty($property, $value);
        }
        self::assertSame($id, $def->save());
        return $def;
    }

    /** a mapping as the mapping form saves it, unlike the one ServiceSource gives */
    private static function editedMapping(string $storeMode = 'update'): Mapping
    {
        return new Mapping([
            ['to' => 'relation........', 't' => 'copyfield', 'p' => ['field2copy' => 'key']],
            ['to' => 'text...........1', 't' => 'copyfield', 'p' => ['field2copy' => 'title']],
        ], ['relation........'], $storeMode, ['{ids:x}'], '{recompute:y}', '{index:id}');
    }

    /** @param array<string, string> $props  a definition over ServiceSource, not stored */
    private static function unsaved(array $props): Definition
    {
        $def = new Definition();
        $def->setNew(self::DEF, self::SLICE, 'prices');
        $props += ['source' => self::SOURCE, 'mapping' => self::NO_PARAM_MAPPING, 'key_fields' => '["relation........"]', 'store_mode' => 'update/insert'];
        foreach ($props as $property => $value) {
            $def->setProperty($property, $value);
        }
        return $def;
    }

    /** @return string a run of DEF, as Service starts it */
    private static function importRun(): string
    {
        $def = Definition::fresh(self::DEF) ?? throw new \LogicException('No definition');
        return (string) DB_AA::transaction(static fn() => Run::start([
            'subject'     => self::DEF,
            'user'        => self::USER,
            'position'    => RunCursor::START,
            'mode'        => 'run',
            'snapshot'    => json_encode($def->snapshot(), JSON_THROW_ON_ERROR),
            'stream_keys' => '["s1"]',
            'trigger'     => 'manual',
        ]))->getId();
    }

    /** the stream state and the catalog of DEF */
    private static function ownedRecords(): void
    {
        $state = StreamState::create(self::DEF);
        $state->record('s1', ['v' => '2026-10']);
        $state->store();
        $catalog = Catalog::create(self::DEF);
        $catalog->addPage(new CatalogPage([new CatalogEntry('a', 'Alpha')]), self::NOW);
        $catalog->store();
    }

    /** @return list<string> the ids of the stored import runs */
    private static function runIds(): array
    {
        $rows = array_filter(TableDb::rows('object_text'), static fn(array $r): bool => ($r['property'] === 'aa_type') && ($r['value'] === Run::class));
        return array_values(array_map(static fn(array $r): string => (string) $r['object_id'], $rows));
    }

    /** whether the rows of definition $id were read FOR UPDATE before the first write */
    private static function lockedBeforeRun(string $id): bool
    {
        foreach (TableDb::$log as $sql) {
            if (str_starts_with($sql, 'SELECT') && str_contains($sql, $id) && str_ends_with($sql, ' FOR UPDATE')) {
                return true;
            }
            if (str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'DELETE')) {
                return false;
            }
        }
        return false;
    }

    /** the index in TableDb::$log of the first statement $match accepts */
    private static function firstIndex(\Closure $match): ?int
    {
        foreach (TableDb::$log as $i => $sql) {
            if ($match($sql)) {
                return $i;
            }
        }
        return null;
    }

    /** @return list<string> the params of the logged failures of the imports */
    private static function logged(): array
    {
        return array_values(array_map(static fn(array $r): string => (string) $r['params'], array_filter(TableDb::rows('log'), static fn(array $r): bool => $r['type'] === Definition::ERROR_EVENT)));
    }

    /** @return list<string> the params of the logged starts of a baseline */
    private static function baselinesLogged(): array
    {
        return array_values(array_map(static fn(array $r): string => (string) $r['params'], array_filter(TableDb::rows('log'), static fn(array $r): bool => $r['type'] === Definition::BASELINE_EVENT)));
    }

    /** @var array<string, array<string, string>> uid => slice => perms, as the perm storage keeps them */
    public static array $stored = [];

    /** The rights AA::$perm reads from the storage: those of $byUid, else those the session keeps
     *  for its user - the tests change them with perms().
     *  @param array<string, array<string, string>> $byUid */
    private static function storedPerms(array $byUid): void
    {
        self::$stored = $byUid;
        \AA::$perm   = new class ([]) extends \AA_Perm {
            public function getUserPerms($uid, $objectType, $flags = 0): array
            {
                if ($objectType !== 'slice') {
                    return [];
                }
                return ServiceTest::$stored[(string) $uid] ?? ((($GLOBALS['permission_uid'] ?? null) === $uid) ? ($GLOBALS['permission_to']['slice'] ?? []) : []);
            }
        };
    }

    /** @return array{string, string} */
    private static function codeOf(StartResult $r): array
    {
        return [$r->code, $r->reason];
    }
}
