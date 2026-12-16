<?php

declare(strict_types=1);

// The constants the legacy boot needs come with fixtures/object_form_fixtures.php.

namespace {

    // the probe below extends a class of include/stringexpand.php, which the legacy boot loads
    require_once __DIR__ . '/fixtures/object_form_fixtures.php';

    /** {testplannedtaskmode:read|throw} - the permission mode while the expression expands */
    class AA_Stringexpand_Testplannedtaskmode extends AA_Stringexpand_Nevercache
    {
        public function expand($what = ''): string
        {
            if ($what === 'throw') {
                throw new RuntimeException('the task failed');
            }
            return 'mode-' . AA::$perm->getPermMode();
        }
    }
}

namespace Tests\Unit\Legacy {

    use AA;
    use AA_Plannedtask;
    use PHPUnit\Framework\TestCase;
    use RuntimeException;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * A slice set to "Only by Planned tasks" lets {updateitem} through in the permission mode "cron".
     * The queue sets the mode for all its tasks; a task that an event runs at once, inside the request
     * that saved the item, has to get it for its own run - and give the mode of the request back.
     */
    final class PlannedtaskPermModeTest extends TestCase
    {
        private const MODULE = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
        private const TASK   = 'c6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c6';

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            class_exists('AA_Perm');                               // include/perm_core.php sets AA::$perm ...
            AA::$perm ??= new \AA_Perm([PERM_LIB, 'Reader']);       // ... once; a test before may have put back the null it found
            AA::$perm->setPermMode('');
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            RecordingDb::reset();
            AA::$slice_id = null;
            AA::$perm->setPermMode('');
        }

        private static function task(string $expression): AA_Plannedtask
        {
            $task = new AA_Plannedtask(['task' => $expression]);
            $task->setId(self::TASK)->setOwnerId(self::MODULE)->setName('task');
            return $task;
        }

        public function test_toexecutelater_runsInCronModeAndGivesTheRequestItsModeBack(): void
        {
            $ret = self::task('{testplannedtaskmode:read}')->toexecutelater();

            $this->assertStringContainsString('mode-cron', $ret);
            $this->assertSame('', AA::$perm->getPermMode());
        }

        public function test_toexecutelater_conditionRunsInCronModeToo(): void
        {
            $task = new AA_Plannedtask(['task' => 'done', 'condition' => '{ifeq:{testplannedtaskmode:read}:mode-cron:1:0}']);
            $task->setId(self::TASK)->setOwnerId(self::MODULE)->setName('task');

            $this->assertStringContainsString(':=done', $task->toexecutelater());
        }

        public function test_toexecutelater_modeGivenBackWhenTheTaskThrows(): void
        {
            try {
                self::task('{testplannedtaskmode:throw}')->toexecutelater();
                $this->fail('the task should have thrown');
            } catch (RuntimeException $e) {
                $this->assertSame('the task failed', $e->getMessage());
            }
            $this->assertSame('', AA::$perm->getPermMode());
        }

        public function test_toexecutelater_keepsCronModeOfTheQueue(): void
        {
            AA::$perm->setPermMode('cron');

            self::task('{testplannedtaskmode:read}')->toexecutelater();

            $this->assertSame('cron', AA::$perm->getPermMode());
        }
    }
}
