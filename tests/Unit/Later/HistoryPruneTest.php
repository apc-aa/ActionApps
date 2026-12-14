<?php

declare(strict_types=1);

// the queue and AA_Slice need the constants include/config.php gives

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
    ] as $k => $v) {
        if (!defined($k)) {
            define($k, $v);
        }
    }
}

namespace Tests\Unit\Later {

    use AA\Later\BatchBudget;
    use AA\Later\HistoryPrune;
    use AA\Util\ChangesMonitor;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;
    use Tests\Unit\Later\Fixtures\HistoryTables;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;

    /**
     * The history of items is deleted only where the slice says so: older than its days by the nightly
     * run, all of it on request - item by item of that slice, in steps the queue can interrupt.
     */
    final class HistoryPruneTest extends TestCase
    {
        private const SLICE = '5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a';
        private const OTHER = '6b6b6b6b6b6b6b6b6b6b6b6b6b6b6b6b';
        private const DAY   = 86400;

        private FakeSlice $slice;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../../../include/constants.php';
            require_once __DIR__ . '/../../../include/util.php';
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
            require_once __DIR__ . '/fixtures/HistoryTables.php';
        }

        protected function setUp(): void
        {
            TableDb::reset();
            HistoryTables::answer();
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb(), new TableDb()];
            $this->slice         = new FakeSlice(self::SLICE);
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
        }

        // ---------------------------------------------------------------- the setting

        /** @return array<string, array{string, ?int}> */
        public static function settings(): array
        {
            return [
                'days'          => ['30', 30],
                'spaces around' => [' 10 ', 10],
                'stores none'   => ['0', 0],
                'all'           => ['ALL', null],
                'empty = all'   => ['', null],
                // a slip must not switch the history off, nor delete it
                'two zeros'     => ['00', null],
                'negative'      => ['-5', null],
                'not a number'  => ['10 days', null],
                // would not fit a date
                'centuries'     => ['999999999999999', null],
            ];
        }

        #[DataProvider('settings')]
        public function test_historyDays_readsTheSliceSetting(string $setting, ?int $days): void
        {
            $this->slice->historylog = $setting;

            $this->assertSame($days, $this->slice->historyDays());
        }

        public function test_keptDays_asksTheSliceOfEachNumericRow(): void
        {
            $this->slice->historylog = '30';
            $off                     = new FakeSlice(self::OTHER);
            $off->historylog         = '0';
            TableDb::$tables['object_text'] = [
                self::property('o1', 'historylog', '30'),
                self::property('o1', 'aa_owner', self::SLICE),
                // a row left of other settings of the slice: the slice itself stores none
                self::property('o2', 'historylog', '15'),
                self::property('o2', 'aa_owner', self::OTHER),
                self::property('o3', 'historylog', 'ALL'),
                self::property('o3', 'aa_owner', '7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c'),
                // of a slice that is gone
                self::property('o4', 'historylog', '20'),
                self::property('o4', 'aa_owner', '8d8d8d8d8d8d8d8d8d8d8d8d8d8d8d8d'),
            ];

            $this->assertSame([self::SLICE => 30], HistoryPrune::keptDays());
        }

        // ---------------------------------------------------------------- deleting

        public function test_run_deletesOnlyTheOldHistoryOfTheSlicesItems(): void
        {
            $this->slice->historylog = '30';
            $now                     = time();
            HistoryTables::items(self::SLICE, ['a1', 'a2']);
            HistoryTables::items(self::OTHER, ['b1']);
            HistoryTables::change('old-sec', HistoryTables::id('a1'), $now - 40 * self::DAY);
            HistoryTables::change('old-nano', HistoryTables::id('a2'), ($now - 31 * self::DAY) * 1_000_000_000);
            HistoryTables::change('new-sec', HistoryTables::id('a1'), $now - 29 * self::DAY);
            HistoryTables::change('new-nano', HistoryTables::id('a2'), ($now - 1 * self::DAY) * 1_000_000_000);
            HistoryTables::change('proposal', HistoryTables::id('a1'), $now - 40 * self::DAY, 'p');
            HistoryTables::change('other-slice', HistoryTables::id('b1'), $now - 40 * self::DAY);

            $msg = (new HistoryPrune(self::SLICE))->toexecutelater();

            $this->assertStringStartsWith('2 changes of 2 items deleted', $msg);
            $this->assertSame(['new-sec', 'new-nano', 'proposal', 'other-slice'], array_column(TableDb::rows('change'), 'id'));
            $this->assertSame(['new-sec', 'new-nano', 'proposal', 'other-slice'], array_column(TableDb::rows('change_record'), 'change_id'));
            $this->assertSame([], TableDb::rows('toexecute'), 'done in one run - no follow-up');
        }

        public function test_run_askedForAll_deletesAllTheHistory(): void
        {
            $this->slice->historylog = '0';
            HistoryTables::items(self::SLICE, ['a1']);
            HistoryTables::change('old', HistoryTables::id('a1'), 1_500_000_000);
            HistoryTables::change('today', HistoryTables::id('a1'), time() * 1_000_000_000);
            HistoryTables::change('proposal', HistoryTables::id('a1'), time(), 'p');

            (new HistoryPrune(self::SLICE, true))->toexecutelater();

            $this->assertSame(['proposal'], array_column(TableDb::rows('change'), 'id'), 'a proposal is no history');
        }

        /** @return array<string, array{bool, string}> what was asked for, and the setting when the task runs */
        public static function settingsChangedMeanwhile(): array
        {
            return [
                'all, and the slice stores history again' => [true, 'ALL'],
                'all, and the slice keeps days'           => [true, '30'],
                'old, and the slice keeps all now'        => [false, 'ALL'],
                'old, and the slice stores none'          => [false, '0'],
            ];
        }

        /** the task waits in the queue, and a big history takes hours: the setting of the moment decides */
        #[DataProvider('settingsChangedMeanwhile')]
        public function test_run_afterTheSettingChanged_deletesNothing(bool $all, string $setting): void
        {
            $this->slice->historylog = $setting;
            HistoryTables::items(self::SLICE, ['a1']);
            HistoryTables::change('old', HistoryTables::id('a1'), 1_500_000_000);

            $msg = (new HistoryPrune(self::SLICE, $all))->toexecutelater();

            $this->assertStringStartsWith('nothing deleted', $msg);
            $this->assertCount(1, TableDb::rows('change'));
            $this->assertSame([], TableDb::rows('toexecute'));
        }

        public function test_run_ofASliceThatIsGone_deletesNothing(): void
        {
            $gone = '8d8d8d8d8d8d8d8d8d8d8d8d8d8d8d8d';
            HistoryTables::items($gone, ['b1']);
            HistoryTables::change('old', HistoryTables::id('b1'), 1_500_000_000);

            $this->assertStringStartsWith('nothing deleted', (new HistoryPrune($gone, true))->toexecutelater());
            $this->assertCount(1, TableDb::rows('change'));
        }

        public function test_run_outOfTime_queuesTheRestFromTheLastItemDone(): void
        {
            $this->slice->historylog = '0';
            $names                   = array_map(static fn(int $i): string => sprintf('%03x', $i), range(1, 2 * HistoryPrune::ITEMS + 200));
            HistoryTables::items(self::SLICE, $names);
            foreach ($names as $name) {
                HistoryTables::change("c$name", HistoryTables::id($name), 1_500_000_000);
            }
            $done = array_slice(HistoryTables::byId($names), 0, HistoryPrune::ITEMS);

            $first = (new HistoryPrune(self::SLICE, true))->prune(new BatchBudget(0.0), null);

            $this->assertStringStartsWith(sprintf('%1$d changes of %1$d items deleted', HistoryPrune::ITEMS), $first);
            $this->assertStringEndsWith('goes on after the item ' . HistoryTables::id((string) end($done)), $first);
            $this->assertSame([], array_intersect(array_map(static fn(string $name): string => "c$name", $done), array_column(TableDb::rows('change'), 'id')), 'the first items by id are done');
            $this->assertCount(HistoryPrune::ITEMS + 200, TableDb::rows('change'));
            $queued = TableDb::rows('toexecute');
            $this->assertCount(1, $queued);
            $this->assertSame('HistoryPrune_' . self::SLICE . ':all', $queued[0]['selector']);
            $this->assertTrue(HistoryPrune::isPlanned(self::SLICE));

            // the follow-up as the queue would run it
            $rest = unserialize($queued[0]['object']);
            $this->assertInstanceOf(HistoryPrune::class, $rest);
            TableDb::$tables['toexecute'] = [];
            $second = $rest->toexecutelater();

            $this->assertStringStartsWith(sprintf('%1$d changes of %1$d items deleted', HistoryPrune::ITEMS + 200), $second);
            $this->assertSame([], TableDb::rows('change'));
            $this->assertSame([], TableDb::rows('toexecute'));
            $this->assertFalse(HistoryPrune::isPlanned(self::SLICE));
        }

        /** the last step took exactly the items left: one more run finds none and ends */
        public function test_run_withAFullLastStep_endsByARunThatFindsNothing(): void
        {
            $this->slice->historylog = '0';
            HistoryTables::items(self::SLICE, array_map(static fn(int $i): string => "i$i", range(1, HistoryPrune::ITEMS)));

            (new HistoryPrune(self::SLICE, true))->prune(new BatchBudget(0.0), null);
            $queued = TableDb::rows('toexecute');
            $this->assertCount(1, $queued);
            TableDb::$tables['toexecute'] = [];

            $this->assertStringStartsWith('0 changes of 0 items deleted', unserialize($queued[0]['object'])->toexecutelater());
            $this->assertSame([], TableDb::rows('toexecute'));
        }

        /** the next run could not ask for the items after such an id - it would start from the first one, for ever */
        public function test_run_endingAStepAtAnIdThatIsNone_goesOnFromTheLastWholeId(): void
        {
            $this->slice->historylog = '0';
            $names                   = array_map(static fn(int $i): string => "i$i", range(1, HistoryPrune::ITEMS - 1));
            HistoryTables::items(self::SLICE, $names);
            // 15 bytes, as an old id whose last zero byte was cut; sorted after all the others
            TableDb::$tables['item'][] = ['id' => str_repeat("\xff", 15), 'slice_id' => self::SLICE, 'status_code' => 1];

            $msg = (new HistoryPrune(self::SLICE, true))->prune(new BatchBudget(0.0), null);

            $last = HistoryTables::byId($names)[count($names) - 1];
            $this->assertStringEndsWith('goes on after the item ' . HistoryTables::id($last), $msg);
            $this->assertCount(1, TableDb::rows('toexecute'));
        }

        public function test_run_withAStepOfNoWholeId_fails(): void
        {
            $this->slice->historylog = '0';
            for ($i = 0; $i < HistoryPrune::ITEMS; ++$i) {
                TableDb::$tables['item'][] = ['id' => pack('n', $i) . str_repeat("\xff", 13), 'slice_id' => self::SLICE, 'status_code' => 1];
            }

            $this->expectException(\RuntimeException::class);
            (new HistoryPrune(self::SLICE, true))->prune(new BatchBudget(0.0), null);
        }

        public function test_plan_whileSuchARunWaits_addsNothing(): void
        {
            HistoryPrune::plan(self::SLICE, true);
            HistoryPrune::plan(self::SLICE, true);

            $this->assertCount(1, TableDb::rows('toexecute'));
            $this->assertTrue(HistoryPrune::isPlanned(self::SLICE));
            $this->assertFalse(HistoryPrune::isPlanned(self::OTHER));
        }

        /** the slice was switched from days to none while its nightly run waited: that run will delete nothing */
        public function test_plan_ofAll_whileARunByAgeWaits_isQueuedBesideIt(): void
        {
            HistoryPrune::plan(self::SLICE);
            $this->assertFalse(HistoryPrune::isPlanned(self::SLICE), 'no run deleting all waits');

            HistoryPrune::plan(self::SLICE, true);

            $this->assertSame(['HistoryPrune_' . self::SLICE, 'HistoryPrune_' . self::SLICE . ':all'], array_column(TableDb::rows('toexecute'), 'selector'));
            $this->assertTrue(HistoryPrune::isPlanned(self::SLICE));
        }

        public function test_nightlyRun_plansTheSlicesKeepingDays(): void
        {
            $this->slice->historylog = '30';
            TableDb::$tables['object_text'] = [
                self::property('o1', 'historylog', '30'),
                self::property('o1', 'aa_owner', self::SLICE),
            ];

            $msg = (new HistoryPrune())->toexecutelater();

            $this->assertSame('history is deleted by age in 1 slices', $msg);
            $this->assertSame(['HistoryPrune_' . self::SLICE], array_column(TableDb::rows('toexecute'), 'selector'));
        }

        // ---------------------------------------------------------------- the estimate

        public function test_estimate_ofASmallSlice_isTheExactCount(): void
        {
            HistoryTables::items(self::SLICE, ['a1', 'a2']);
            HistoryTables::items(self::OTHER, ['b1']);
            HistoryTables::change('c1', HistoryTables::id('a1'), 1_500_000_000);
            HistoryTables::change('c2', HistoryTables::id('a1'), 1_600_000_000);
            HistoryTables::change('c3', HistoryTables::id('a2'), 1_600_000_000, 'p');
            HistoryTables::change('c4', HistoryTables::id('b1'), 1_600_000_000);

            $this->assertSame([2, false], HistoryPrune::estimate(self::SLICE));
            $this->assertSame([0, false], HistoryPrune::estimate('7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c'));
        }

        public function test_estimate_ofABigSlice_countsASampleOfItsItems(): void
        {
            $names = array_map(static fn(int $i): string => sprintf('%03x', $i), range(1, 4 * HistoryPrune::SAMPLE));
            HistoryTables::items(self::SLICE, $names);
            foreach ($names as $name) {   // 3 changes an item
                foreach ([1, 2, 3] as $n) {
                    HistoryTables::change("c$name-$n", HistoryTables::id($name), 1_500_000_000 + $n);
                }
            }

            $this->assertSame([12 * HistoryPrune::SAMPLE, true], HistoryPrune::estimate(self::SLICE));
        }

        /** a few items with a history among many without: the sample meets none of them */
        public function test_estimate_whenTheSampleMeetsNoHistory_asksWhetherThereIsAny(): void
        {
            $names = array_map(static fn(int $i): string => sprintf('%03x', $i), range(1, 2 * HistoryPrune::SAMPLE));
            HistoryTables::items(self::SLICE, $names);

            $this->assertSame([0, false], HistoryPrune::estimate(self::SLICE), 'none at all');

            $last = HistoryTables::byId($names)[2 * HistoryPrune::SAMPLE - 1];
            HistoryTables::change('c1', HistoryTables::id($last), 1_500_000_000);

            $this->assertSame([null, true], HistoryPrune::estimate(self::SLICE), 'some, their number unknown');
        }

        // ---------------------------------------------------------------- ChangesMonitor::deleteChanges()

        public function test_deleteChanges_byDefault_takesHistoryAndProposalsOfTheResources(): void
        {
            HistoryTables::change('h1', 'res-1', 1_500_000_000);
            HistoryTables::change('p1', 'res-1', 1_500_000_000, 'p');
            HistoryTables::change('h2', 'res-2', 1_500_000_000);

            $this->assertSame(2, ChangesMonitor::deleteChanges(['res-1']));

            $this->assertSame(['h2'], array_column(TableDb::rows('change'), 'id'));
            $this->assertSame(['h2'], array_column(TableDb::rows('change_record'), 'change_id'));
            $this->assertSame(0, ChangesMonitor::deleteChanges([]));
        }

        public function test_deleteChanges_ofManyChanges_deletesInChunks(): void
        {
            for ($i = 0; $i < 1200; ++$i) {
                HistoryTables::change("c$i", 'res-1', 1_500_000_000 + $i);
            }
            TableDb::$log = [];

            $this->assertSame(1200, ChangesMonitor::deleteChanges(['res-1'], ['h']));

            $this->assertSame([], TableDb::rows('change'));
            $this->assertSame([], TableDb::rows('change_record'));
            $deletes = array_filter(TableDb::$log, static fn(string $sql): bool => str_starts_with($sql, 'DELETE LOW_PRIORITY FROM `change` '));
            $this->assertCount(3, $deletes, '500 ids a statement');
        }

        // ---------------------------------------------------------------- helpers

        /** @return array<string, int|string> */
        private static function property(string $object_id, string $property, string $value): array
        {
            return ['id' => count(TableDb::$tables['object_text'] ?? []) + 1, 'object_id' => $object_id, 'priority' => 0, 'property' => $property, 'value' => $value];
        }
    }
}
