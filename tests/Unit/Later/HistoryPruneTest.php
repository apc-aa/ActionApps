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

    use AA\Later\HistoryPrune;
    use AA\Util\ChangesMonitor;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Central\Package\Fixtures\TableDb;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;

    /**
     * The history of items is deleted only where the slice says so: older than its days by the nightly
     * run, all of it on request - item by item of that slice, in steps the queue can interrupt.
     */
    final class HistoryPruneTest extends TestCase
    {
        private const SLICE = '5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a';
        private const OTHER = '6b6b6b6b6b6b6b6b6b6b6b6b6b6b6b6b';
        /** 2026-01-01 */
        private const NOW   = 1_767_225_600;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../../../include/constants.php';
            require_once __DIR__ . '/../../../include/util.php';
            require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            require_once __DIR__ . '/../Central/Package/fixtures/TableDb.php';
        }

        protected function setUp(): void
        {
            TableDb::reset();
            $GLOBALS['spareDBs'] = [new TableDb(), new TableDb(), new TableDb()];
        }

        // ---------------------------------------------------------------- the setting

        /** @return array<string, array{mixed, ?int}> */
        public static function settings(): array
        {
            return [
                'days'           => ['30', 30],
                'days as number' => [7, 7],
                'spaces around'  => [' 10 ', 10],
                'all'            => ['ALL', null],
                'empty = all'    => ['', null],
                'not set'        => [null, null],
                'stores none'    => ['0', null],
                'negative'       => ['-5', null],
                'not a number'   => ['10 days', null],
            ];
        }

        #[DataProvider('settings')]
        public function test_days_onlyAPositiveNumberDeletesByAge(mixed $setting, ?int $days): void
        {
            $this->assertSame($days, HistoryPrune::days($setting));
        }

        public function test_keptDays_asksTheSliceOfEachNumericRow(): void
        {
            $kept          = new FakeSlice(self::SLICE);
            $kept->historylog = '30';
            $off           = new FakeSlice(self::OTHER);
            $off->historylog  = '0';
            TableDb::$tables['object_text'] = [
                self::property('o1', 'historylog', '30'),
                self::property('o1', 'aa_owner', self::SLICE),
                // a row left of other settings of the slice: the slice itself stores none
                self::property('o2', 'historylog', '15'),
                self::property('o2', 'aa_owner', self::OTHER),
                self::property('o3', 'historylog', 'ALL'),
                self::property('o3', 'aa_owner', '7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c'),
            ];

            $this->assertSame([self::SLICE => 30], HistoryPrune::keptDays());
        }

        // ---------------------------------------------------------------- deleting

        public function test_run_deletesOnlyTheOldHistoryOfTheSlicesItems(): void
        {
            $day = 86400;
            self::items(self::SLICE, ['a1', 'a2']);
            self::items(self::OTHER, ['b1']);
            self::change('old-sec', self::id('a1'), self::NOW - 40 * $day);
            self::change('old-nano', self::id('a2'), (self::NOW - 31 * $day) * 1_000_000_000);
            self::change('new-sec', self::id('a1'), self::NOW - 29 * $day);
            self::change('new-nano', self::id('a2'), (self::NOW - 1 * $day) * 1_000_000_000);
            self::change('proposal', self::id('a1'), self::NOW - 40 * $day, 'p');
            self::change('other-slice', self::id('b1'), self::NOW - 40 * $day);

            $msg = (new HistoryPrune(self::SLICE, self::NOW - 30 * $day))->toexecutelater();

            $this->assertStringStartsWith('2 changes of 2 items deleted', $msg);
            $this->assertSame(['new-sec', 'new-nano', 'proposal', 'other-slice'], array_column(TableDb::rows('change'), 'id'));
            $this->assertSame(['new-sec', 'new-nano', 'proposal', 'other-slice'], array_column(TableDb::rows('change_record'), 'change_id'));
            $this->assertSame([], TableDb::rows('toexecute'), 'done in one run - no follow-up');
        }

        public function test_run_withoutADate_deletesAllTheHistory(): void
        {
            self::items(self::SLICE, ['a1']);
            self::change('old', self::id('a1'), 1_500_000_000);
            self::change('today', self::id('a1'), self::NOW * 1_000_000_000);
            self::change('proposal', self::id('a1'), self::NOW, 'p');

            (new HistoryPrune(self::SLICE))->toexecutelater();

            $this->assertSame(['proposal'], array_column(TableDb::rows('change'), 'id'), 'a proposal is no history');
        }

        public function test_run_outOfTime_queuesTheRestFromTheLastItemDone(): void
        {
            $names = array_map(static fn(int $i): string => sprintf('%03x', $i), range(1, 450));
            self::items(self::SLICE, $names);
            foreach ($names as $name) {
                self::change("c$name", self::id($name), 1_500_000_000);
            }

            $first = (new HistoryPrune(self::SLICE))->prune(static fn(): bool => true);

            $this->assertStringContainsString('200 changes of 200 items deleted', $first);
            $this->assertStringContainsString('250 items left', $first);
            $this->assertCount(250, TableDb::rows('change'));
            $queued = TableDb::rows('toexecute');
            $this->assertCount(1, $queued);
            $this->assertSame('HistoryPrune_' . self::SLICE . ':rest', $queued[0]['selector']);

            // the follow-up as the queue would run it
            $rest = unserialize($queued[0]['object']);
            $this->assertInstanceOf(HistoryPrune::class, $rest);
            TableDb::$tables['toexecute'] = [];
            $second = $rest->toexecutelater();

            $this->assertStringStartsWith('250 changes of 250 items deleted', $second);
            $this->assertSame([], TableDb::rows('change'));
            $this->assertSame([], TableDb::rows('toexecute'));
        }

        public function test_run_whileAFollowUpWaits_doesNothing(): void
        {
            self::items(self::SLICE, ['a1']);
            self::change('old', self::id('a1'), 1_500_000_000);
            TableDb::$tables['toexecute'] = [['id' => 1, 'selector' => 'HistoryPrune_' . self::SLICE . ':rest', 'priority' => 10, 'execute_after' => self::NOW, 'object' => '', 'params' => '', 'created' => self::NOW, 'aa_user' => '']];

            $msg = (new HistoryPrune(self::SLICE))->toexecutelater();

            $this->assertSame('the previous run is not finished yet', $msg);
            $this->assertCount(1, TableDb::rows('change'));
            $this->assertTrue(HistoryPrune::isPlanned(self::SLICE));
        }

        // ---------------------------------------------------------------- the estimate

        public function test_sample_spreadsOverTheWholeList(): void
        {
            $ids = array_map('strval', range(0, 999));

            $this->assertSame(['0', '250', '500', '750'], HistoryPrune::sample($ids, 4));
            $this->assertSame(['0', '1', '2'], HistoryPrune::sample(['0', '1', '2'], 4), 'a short list is taken whole');
            $this->assertSame([], HistoryPrune::sample([], 4));
        }

        public function test_estimate_ofASmallSlice_isTheExactCount(): void
        {
            self::items(self::SLICE, ['a1', 'a2']);
            self::items(self::OTHER, ['b1']);
            self::change('c1', self::id('a1'), 1_500_000_000);
            self::change('c2', self::id('a1'), 1_600_000_000);
            self::change('c3', self::id('a2'), 1_600_000_000, 'p');
            self::change('c4', self::id('b1'), 1_600_000_000);

            $this->assertSame([2, false], HistoryPrune::estimate(self::SLICE));
            $this->assertSame([0, false], HistoryPrune::estimate('7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c7c'));
        }

        public function test_estimate_ofABigSlice_countsASampleOfItsItems(): void
        {
            $names = array_map(static fn(int $i): string => sprintf('%03x', $i), range(1, 800));
            self::items(self::SLICE, $names);
            foreach ($names as $name) {   // 3 changes an item
                foreach ([1, 2, 3] as $n) {
                    self::change("c$name-$n", self::id($name), 1_500_000_000 + $n);
                }
            }

            $this->assertSame([2400, true], HistoryPrune::estimate(self::SLICE));
        }

        // ---------------------------------------------------------------- ChangesMonitor::deleteChanges()

        public function test_deleteChanges_byDefault_takesHistoryAndProposalsOfTheResources(): void
        {
            self::change('h1', 'res-1', 1_500_000_000);
            self::change('p1', 'res-1', 1_500_000_000, 'p');
            self::change('h2', 'res-2', 1_500_000_000);

            $this->assertSame(2, ChangesMonitor::deleteChanges(['res-1']));

            $this->assertSame(['h2'], array_column(TableDb::rows('change'), 'id'));
            $this->assertSame(['h2'], array_column(TableDb::rows('change_record'), 'change_id'));
            $this->assertSame(0, ChangesMonitor::deleteChanges([]));
        }

        public function test_deleteChanges_ofManyChanges_deletesInChunks(): void
        {
            for ($i = 0; $i < 1200; ++$i) {
                self::change("c$i", 'res-1', 1_500_000_000 + $i);
            }
            TableDb::$log = [];

            $this->assertSame(1200, ChangesMonitor::deleteChanges(['res-1'], ['h']));

            $this->assertSame([], TableDb::rows('change'));
            $this->assertSame([], TableDb::rows('change_record'));
            $deletes = array_filter(TableDb::$log, static fn(string $sql): bool => str_starts_with($sql, 'DELETE LOW_PRIORITY FROM `change` '));
            $this->assertCount(3, $deletes, '500 ids a statement');
        }

        // ---------------------------------------------------------------- helpers

        /** an id as AA makes them - not every 32 hex digits can be packed */
        private static function id(string $name): string
        {
            return string2id($name);
        }

        /** The id packed, as MySQL returns the column; TableDb compares the slice_id as hex.
         *  @param string[] $names */
        private static function items(string $slice_id, array $names): void
        {
            foreach ($names as $name) {
                TableDb::$tables['item'][] = ['id' => pack_id(self::id($name)), 'slice_id' => $slice_id, 'status_code' => 1];
            }
        }

        private static function change(string $id, string $resource_id, int $time, string $type = 'h'): void
        {
            TableDb::$tables['change'][]        = ['id' => $id, 'time' => $time, 'user' => 'u', 'type' => $type, 'resource_id' => $resource_id];
            TableDb::$tables['change_record'][] = ['id' => count(TableDb::$tables['change_record'] ?? []) + 1, 'change_id' => $id, 'selector' => 'headline........', 'priority' => 0, 'type' => 'string', 'value' => 'x'];
        }

        /** @return array<string, int|string> */
        private static function property(string $object_id, string $property, string $value): array
        {
            return ['id' => count(TableDb::$tables['object_text'] ?? []) + 1, 'object_id' => $object_id, 'priority' => 0, 'property' => $property, 'value' => $value];
        }
    }
}
