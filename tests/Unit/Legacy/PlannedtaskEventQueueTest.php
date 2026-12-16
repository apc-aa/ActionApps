<?php

declare(strict_types=1);

// The constants the legacy boot needs come with fixtures/object_form_fixtures.php.

namespace Tests\Unit\Legacy;

require_once __DIR__ . '/fixtures/object_form_fixtures.php';

use AA;
use AA_Plannedtask;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Legacy\Fixtures\RecordingDb;

/**
 * A task run by an event with "+ seconds" waits in the queue. Each saved item waits for its own run:
 * with one queue row per task, an item saved while another one waited got no run at all.
 */
final class PlannedtaskEventQueueTest extends TestCase
{
    private const MODULE = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
    private const TASK   = 'c6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c6';
    private const ITEM_A = '0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a01';
    private const ITEM_B = '0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b02';

    /** @var string[] selectors of the rows waiting in the queue */
    private static array $waiting = [];

    protected function setUp(): void
    {
        RecordingDb::reset();
        $GLOBALS['spareDBs'] = [new RecordingDb()];
        self::$waiting       = [];
        RecordingDb::$answer = static function (string $sql): array {
            if (preg_match("/FROM `toexecute` WHERE .*selector\\W+'([^']*)'/s", $sql, $m)) {
                return in_array($m[1], self::$waiting, true) ? [['id' => 7, 'execute_after' => time() + 30]] : [];
            }
            return str_contains($sql, 'GET_LOCK') ? [['got' => '1', 'holder' => null]] : [];
        };
    }

    protected function tearDown(): void
    {
        $GLOBALS['spareDBs'] = [];
        RecordingDb::reset();
    }

    private static function task(?string $item_id = null): AA_Plannedtask
    {
        $task = new AA_Plannedtask(['task' => 'done']);
        $task->setId(self::TASK)->setOwnerId(self::MODULE)->setName('task');
        if ($item_id) {
            $task->setProperty('item_id', $item_id);
        }
        return $task;
    }

    /** @return string[] */
    private static function queued(): array
    {
        return array_column(RecordingDb::inserts('toexecute'), 'selector');
    }

    public function test_schedule_eventRun_waitsUnderTheItem(): void
    {
        self::task(self::ITEM_A)->schedule(time() + 60, self::ITEM_A);

        $this->assertSame(['Plannedtask_' . self::TASK . ':' . self::ITEM_A], self::queued());
    }

    public function test_schedule_eventRun_anotherItemWaitingDoesNotStopIt(): void
    {
        self::$waiting = ['Plannedtask_' . self::TASK, 'Plannedtask_' . self::TASK . ':' . self::ITEM_A];

        self::task(self::ITEM_B)->schedule(time() + 60, self::ITEM_B);

        $this->assertSame(['Plannedtask_' . self::TASK . ':' . self::ITEM_B], self::queued());
    }

    public function test_schedule_eventRun_theSameItemWaitsOnce(): void
    {
        self::$waiting = ['Plannedtask_' . self::TASK . ':' . self::ITEM_A];

        self::task(self::ITEM_A)->schedule(time() + 60, self::ITEM_A);

        $this->assertSame([], self::queued());
    }

    /** the run by the clock keeps the row of the task - also for a task with an item set as its context */
    public function test_schedule_runByTheClock_waitsUnderTheTask(): void
    {
        self::task(self::ITEM_A)->schedule(time() + 60);

        $this->assertSame(['Plannedtask_' . self::TASK], self::queued());
    }

    /** a task saved again must not run as it was - neither "Run now" nor the runs waiting for items */
    public function test_aftersave_cancelsTheRunsWaitingForItems(): void
    {
        self::task()->aftersave();

        $deletes = implode("\n", array_filter(RecordingDb::$log, static fn(string $s): bool => (bool) preg_match('/^DELETE\b.*\btoexecute\b/is', $s)));
        $this->assertStringContainsString("'Plannedtask_" . self::TASK . "'", $deletes);
        $this->assertStringContainsString("LIKE 'Plannedtask\\_" . self::TASK . ":%'", $deletes);
    }
}
