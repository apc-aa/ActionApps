<?php

declare(strict_types=1);

// The store path (item_content → locsess) needs the constants include/config.php
// normally provides. Safe test values, defined before the first legacy class loads.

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

namespace Tests\Unit\IO {

    use AA;
    use AA\Import\Mapping;
    use AA\IO\Saver;
    use AA\IO\SourceRefused;
    use AA\IO\SourceUnavailable;
    use AA\Later\BatchBudget;
    use AA_Field;
    use AA_Value;
    use ItemContent;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\IO\Fixtures\ArrayGrabber;
    use Tests\Unit\IO\Fixtures\RecordingSaver;
    use Tests\Unit\Legacy\Fixtures\FakeFields;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * Saver::run() over a grabber of fixed items into a fake slice. complete4Insert() and
     * validate4Update() run for real; the slice comes from FakeSlice (no fields), the
     * permission to fill the active bin from the permission cache globals. A RecordingDb
     * handle is the only database: a dry run must leave it untouched.
     *
     * Each test in its own process: ItemContent loads include/locsess.php, whose getDB()
     * collides with the stub tests/Unit/IO/DB loads when that directory runs first.
     */
    #[RunTestsInSeparateProcesses]
    final class SaverTest extends TestCase
    {
        private const SLICE = '5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a';
        private const ITEM1 = '1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a';
        private const ITEM2 = '2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a';
        private const ITEM3 = '3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a3a';
        /** the storeItem() flags of an import: no cache invalidation, the date of posting not given (setGivenPostDate()) */
        private const IMPORT_FLAGS = [false, null, null, null, null, false];

        private ?string $slice_id_before = null;

        private FakeSlice $slice;

        protected function setUp(): void
        {
            // not in setUpBeforeClass(): that one runs in the parent process as well; the
            // warnings are locsess.php missing the web request and config of a real install
            set_error_handler(static fn() => true, E_WARNING | E_DEPRECATED);
            try {
                require_once __DIR__ . '/../Legacy/fixtures/store_fixtures.php';
            } finally {
                restore_error_handler();
            }
            require_once __DIR__ . '/fixtures/ArrayGrabber.php';
            require_once __DIR__ . '/fixtures/RecordingSaver.php';
            $this->slice = new FakeSlice(self::SLICE);
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            // anonymous user ('' - no $auth) allowed to edit all items, so complete4Insert()
            // puts the item into the active bin instead of refusing it
            $GLOBALS['permission_uid'] = '';
            $GLOBALS['permission_to']  = ['aa' => [AA_ID => ''], 'slice' => [self::SLICE => PS_EDIT_ALL_ITEMS]];
            $this->slice_id_before     = AA::$slice_id;
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            unset($GLOBALS['permission_uid'], $GLOBALS['permission_to']);
            AA::$slice_id = $this->slice_id_before;
            RecordingDb::reset();
        }

        // ------------------------------------------------------------ helpers

        private function item(string $id, array $values = []): ItemContent
        {
            $content = new ItemContent();
            $content->setItemID($id);
            foreach ($values as $field_id => $value) {
                $content->setValue($field_id, $value);
            }
            return $content;
        }

        /** @return list<ItemContent> items ITEM1, ITEM2, ... */
        private function items(int $count): array
        {
            return array_map(fn(string $id) => $this->item($id), array_slice([self::ITEM1, self::ITEM2, self::ITEM3], 0, $count));
        }

        /** a clock reading $time as the test advances it */
        private function clock(float &$time): \Closure
        {
            return static function () use (&$time): float {
                return $time;
            };
        }

        /** @return list<ItemContent> one item per key value, ids 000…1, 000…2, ... */
        private function keyed(array $relations): array
        {
            $items = [];
            foreach (array_values($relations) as $i => $relation) {
                $items[] = $this->item(sprintf('%032x', $i + 1), ['relation........' => $relation]);
            }
            return $items;
        }

        private function field(string $id, array $data = []): AA_Field
        {
            return new AA_Field($data + [
                'id'                => $id,
                'text_stored'       => 1,
                'in_item_tbl'       => '',
                'input_show_func'   => 'fld',
                'input_insert_func' => 'qte',
                'input_validate'    => '',
                'multiple'          => 0,
                'content_edit'      => 0,
                'slice_id'          => pack_id(self::SLICE),
            ]);
        }

        /** the texts of the messages the saver recorded up to $verbosity */
        private function texts(Saver $saver, int $verbosity = 1): array
        {
            return array_map(static fn(array $row) => (string) ($row['txt'] ?? $row['err'] ?? ''), $saver->reportRows($verbosity));
        }

        // ------------------------------------------------------------ characterization

        public function test_run_prepareExceptionIsSwallowed(): void
        {
            $grabber = new ArrayGrabber([$this->item(self::ITEM1)], new \Exception('source down'));
            $saver   = new Saver($grabber, null, self::SLICE);

            $this->assertSame([0, 1], $saver->run());
            $this->assertSame(['grabber->prepare() Error: source down'], $this->texts($saver));
            $this->assertSame(0, $grabber->taken);
            // today a grabber that failed to prepare is not finished
            $this->assertSame(0, $grabber->finished);
        }

        public function test_run_dryRunPrintsReport(): void
        {
            $grabber = new ArrayGrabber([$this->item(self::ITEM1, ['headline........' => 'First'])]);
            $saver   = new Saver($grabber, null, self::SLICE);

            $this->expectOutputRegex('/<table .*Saver->run\(\): finish - 1 OK, 0 Err\./s');
            $this->assertSame([1, 0], $saver->run(false));
            $this->assertSame([], RecordingDb::$log, 'a dry run writes nothing');
            $this->assertSame([], $saver->changedIds());
            $this->assertSame(1, $grabber->finished);
        }

        public function test_run_defaultStoreModeOverwrite(): void
        {
            $saver = new Saver(new ArrayGrabber([$this->item(self::ITEM1)]), null, self::SLICE);

            ob_start();
            $saver->run(false);
            ob_end_clean();

            $this->assertContains('AA\IO\Saver->run(): id_mode: old, store_mode: overwrite, transformed item: ', $this->texts($saver, 2));
        }

        public function test_run_transformationDoneInPlaceIsNotStoredAsValue(): void
        {
            // AA_Transformation_Recompute changes the item itself and answers true
            $done  = new class extends \AA_Transformation {
                public function transform($field_id, $itemcontent, $silent = true): \AA_Value|bool|null
                {
                    return true;
                }
            };
            $saver = new Saver(new ArrayGrabber([$this->item(self::ITEM1)]), ['headline........' => $done], self::SLICE);

            ob_start();
            $result = $saver->run(false);
            ob_end_clean();

            $this->assertSame([1, 0], $result);
        }

        public function test_run_emptyKeyFieldCountsError(): void
        {
            $grabber = new ArrayGrabber([$this->item(self::ITEM1, ['relation........' => '  '])]);
            $saver   = new Saver($grabber, null, self::SLICE, 'update/insert', '["relation........"]');

            $this->assertSame([0, 1], $saver->run());
            $this->assertContains('AA\IO\Saver->run(): key condition empty for relation........', $this->texts($saver));
            $this->assertSame([], RecordingDb::$log);
            $this->assertSame(1, $grabber->finished);
        }

        /** @return array<string, array{string, list<int>}> validation output => [ok, err] of one item */
        public static function validationRows(): array
        {
            return [
                'one'                 => ['1', [1, 0]],
                'empty'               => ['', [1, 0]],
                'rows of one + blank' => ["  \n1 - x\n\n1", [1, 0]],
                'text'                => ['no', [0, 1]],
                'one bad row'         => ["1\nno", [0, 1]],
                'starts with 0'       => ['01', [0, 1]],
                'bare 0'              => ['0', [0, 1]],
            ];
        }

        #[DataProvider('validationRows')]
        public function test_addValidate_rowsOutsideImport(string $output, array $expected): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->items(1)), null, self::SLICE, 'update'))->addValidate($output);

            $this->assertSame($expected, $saver->run());
        }

        /** @return array<string, array{array<string, string>, string}> item values => the error text ('' passes) */
        public static function nszmValidations(): array
        {
            $good = ['relation........' => self::ITEM3, 'publish_date....' => '1700000000', 'number..........' => '0'];
            return [
                'all good, value 0' => [$good, ''],
                'no town'           => [['relation........' => 'Praha'] + $good, 'mesto nenalezno'],
                'no date'           => [['publish_date....' => 'x'] + $good, 'chyba datumu'],
                'no value'          => [['number..........' => ''] + $good, 'neni hodnota'],
                'hidden value'      => [['number..........' => 'Hidden'] + $good, 'hidden hodnota'],
            ];
        }

        #[DataProvider('nszmValidations')]
        public function test_addValidate_nszmLoadersFailWithText(array $values, string $error): void
        {
            // the expressions of the NSZM indicator loaders: on error they print text, never a bare 0
            $this->slice->setFields(new FakeFields(self::SLICE, array_map(fn(string $id) => $this->field($id), array_keys($values))));
            $item = $this->item(self::ITEM1);
            foreach ($values as $field_id => $value) {
                $item->setAaValue($field_id, new AA_Value($value));   // with its flag, as a grabber fills it
            }
            $saver = (new RecordingSaver(new ArrayGrabber([$item]), null, self::SLICE, 'update'))
                ->addValidate('{iftype:{relation........}:longid:1 - _#1:mesto nenalezno}')
                ->addValidate('{iftype:{publish_date....}:positive:1 - _#1:chyba datumu}')
                ->addValidate('{ifset:{number..........}:1 - _#1:neni hodnota}')
                ->addValidate('{ifin:{number..........}:idden:hidden hodnota:1 - _#1}');

            $this->assertSame(($error === '') ? [1, 0] : [0, 1], $saver->run());
            if ($error !== '') {
                $this->assertContains("AA\\IO\\Saver->run(): validate failed: $error", $this->texts($saver));
            }
        }

        // ------------------------------------------------------------ through the seams

        public function test_store_receivesDefaultModeAndNoFlags(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber([$this->item(self::ITEM1)]), null, self::SLICE);

            $this->assertSame([1, 0], $saver->run());
            $this->assertCount(1, $saver->stored);
            $this->assertSame(['id' => self::ITEM1, 'mode' => 'overwrite', 'flags' => []], array_diff_key($saver->stored[0], ['content' => 1]));
            $this->assertSame([self::ITEM1], $saver->updatedIds());
            $this->assertSame([], $saver->newIds());
        }

        /** the mark of the stores (an import run) reaches storeItem() as its context - the log row of the item carries it */
        public function test_store_passesTheContextToStoreItem(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber([$this->item(self::ITEM1)]), null, self::SLICE))->setStoreMark('import:' . self::ITEM1);

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame('import:' . self::ITEM1, $saver->stored[0]['context'] ?? null);

            $content = new class extends ItemContent {
                public array $calls = [];

                public function storeItem($mode, $flags = [], string $context = ''): string|false
                {
                    $this->calls[] = [$mode, $flags, $context];
                    return '1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a';
                }
            };
            (new \ReflectionMethod(Saver::class, 'store'))->invoke($saver, $content, 'update', [false], 'import:' . self::ITEM1);
            (new \ReflectionMethod(Saver::class, 'store'))->invoke($saver, $content, 'insert');
            $this->assertSame([['update', [false], 'import:' . self::ITEM1], ['insert', [], '']], $content->calls);
        }

        /** storeItem() acts on contexts of its own ('feed'): a mark is "kind:<32 hex id>" only */
        public function test_setStoreMark_otherShape_isRefused(): void
        {
            foreach (['feed', '', 'import:', 'import:' . strtoupper(self::ITEM1), 'Import:' . self::ITEM1, 'import:' . self::ITEM1 . "\n", 'import:' . self::ITEM1 . 'aa'] as $mark) {
                try {
                    (new RecordingSaver(new ArrayGrabber([]), null, self::SLICE))->setStoreMark($mark);
                    $this->fail("accepted: $mark");
                } catch (\InvalidArgumentException) {
                }
            }
            $this->addToAssertionCount(1);
        }

        public function test_findByKey_foundItemUpdatedOtherInsertedWithNewId(): void
        {
            $grabber = new ArrayGrabber([
                $this->item(self::ITEM1, ['relation........' => 'known']),
                $this->item(self::ITEM2, ['relation........' => 'unknown']),
            ]);
            $saver   = new RecordingSaver($grabber, null, self::SLICE, 'update/insert', '["relation........"]');
            $saver->existing = ['known' => self::ITEM3];

            $this->assertSame([2, 0], $saver->run());
            $this->assertSame([['known'], ['unknown']], $saver->lookups);
            $ids = $saver->storedIds();
            $this->assertSame(self::ITEM3, $ids[0]);
            $this->assertTrue(is_long_id($ids[1]));
            $this->assertNotContains($ids[1], [self::ITEM1, self::ITEM2, self::ITEM3]);
            // outside the import both count as updated - the feed reads it so
            $this->assertSame($ids, $saver->updatedIds());
        }

        public function test_findByKey_foundItemSkippedWhenModeOnlyInserts(): void
        {
            $grabber = new ArrayGrabber([$this->item(self::ITEM1, ['relation........' => 'known'])]);
            $saver   = new RecordingSaver($grabber, null, self::SLICE, 'insert_if_new', '["relation........"]');
            $saver->existing = ['known' => self::ITEM3];

            $this->assertSame([0, 0], $saver->run());
            $this->assertSame([], $saver->stored);
        }

        public function test_store_refusedCountsError(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber([$this->item(self::ITEM1), $this->item(self::ITEM2)]), null, self::SLICE);
            $saver->refuse = [self::ITEM1];

            $this->assertSame([1, 1], $saver->run());
            $this->assertSame([self::ITEM2], $saver->storedIds());
        }

        public function test_run_directFillOfPlainContentThrows(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber([new \AA_Content()]), null, self::SLICE);

            $this->expectException(\UnexpectedValueException::class);
            $saver->run();
        }

        // ------------------------------------------------------------ deadline and limit

        public function test_run_stopsAtDeadline_reachedEndFalse(): void
        {
            $time    = 0.0;
            $grabber = new ArrayGrabber($this->items(3), null, static function () use (&$time): void {
                $time += 1.0;   // each item takes a second
            });
            $saver   = new RecordingSaver($grabber, null, self::SLICE);
            $budget  = new BatchBudget(1.5, 0, 0, $this->clock($time));

            $this->assertSame([2, 0], $saver->run(true, $budget));
            $this->assertSame([self::ITEM1, self::ITEM2], $saver->storedIds());
            $this->assertSame(2, $grabber->taken, 'the item after the deadline is not even taken');
            $this->assertFalse($saver->reachedEnd());
        }

        public function test_run_stopsAtLimit(): void
        {
            $grabber = new ArrayGrabber($this->items(3));
            $saver   = new RecordingSaver($grabber, null, self::SLICE);

            $this->assertSame([2, 0], $saver->run(true, null, 2));
            $this->assertSame([self::ITEM1, self::ITEM2], $saver->storedIds());
            $this->assertSame(2, $grabber->taken);
            $this->assertFalse($saver->reachedEnd());
        }

        public function test_run_limitCountsItemsTakenNotItemsStored(): void
        {
            $items   = $this->items(3);
            $items[0]->setValue('relation........', '');   // empty key - an error, not stored
            $items[1]->setValue('relation........', 'b');
            $items[2]->setValue('relation........', 'c');
            $grabber = new ArrayGrabber($items);
            $saver   = new RecordingSaver($grabber, null, self::SLICE, 'update/insert', '["relation........"]');

            $this->assertSame([1, 1], $saver->run(true, null, 2));
            $this->assertSame(2, $grabber->taken);
            $this->assertFalse($saver->reachedEnd());
        }

        public function test_run_withoutDeadline_reachedEndTrue(): void
        {
            $grabber = new ArrayGrabber($this->items(3));
            $saver   = new RecordingSaver($grabber, null, self::SLICE);

            $this->assertSame([3, 0], $saver->run());
            $this->assertTrue($saver->reachedEnd());

            // a deadline and a limit not reached leave it so
            $grabber = new ArrayGrabber($this->items(3));
            $saver   = new RecordingSaver($grabber, null, self::SLICE);
            $this->assertSame([3, 0], $saver->run(true, new BatchBudget(microtime(true) + 600), 4));
            $this->assertTrue($saver->reachedEnd());
        }

        public function test_run_secondRunResetsReachedEnd(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber($this->items(2)), null, self::SLICE);

            $this->assertSame([2, 0], $saver->run());
            $this->assertTrue($saver->reachedEnd());

            $this->assertSame([1, 0], $saver->run(true, null, 1));
            $this->assertFalse($saver->reachedEnd());
        }

        public function test_run_limitHitOnLastItem_reachedEndFalse(): void
        {
            // the grabber is not asked once more past the limit, so the end is not known yet
            $saver = new RecordingSaver(new ArrayGrabber($this->items(2)), null, self::SLICE);

            $this->assertSame([2, 0], $saver->run(true, null, 2));
            $this->assertFalse($saver->reachedEnd());
        }

        public function test_run_finishCalledWhenStoppedEarly(): void
        {
            $time    = 0.0;
            $grabber = new ArrayGrabber($this->items(3), null, static function () use (&$time): void {
                $time += 1.0;
            });
            $saver   = new RecordingSaver($grabber, null, self::SLICE);

            $this->assertSame([1, 0], $saver->run(true, new BatchBudget(0.5, 0, 0, $this->clock($time))));
            $this->assertSame(1, $grabber->finished);
            $this->assertFalse($saver->reachedEnd());

            $grabber = new ArrayGrabber($this->items(3));
            (new RecordingSaver($grabber, null, self::SLICE))->run(true, null, 1);
            $this->assertSame(1, $grabber->finished);
        }

        public function test_run_budgetSpentBeforePrepare_fetchesNothing(): void
        {
            $grabber = new ArrayGrabber($this->items(2));
            $saver   = new RecordingSaver($grabber, null, self::SLICE);

            $this->assertSame([0, 0], $saver->run(true, new BatchBudget(microtime(true) - 1)));
            $this->assertSame(0, $grabber->prepared, 'nothing is downloaded');
            $this->assertSame(0, $grabber->taken);
            $this->assertSame(0, $grabber->finished);
            $this->assertFalse($saver->reachedEnd());
        }

        public function test_run_prepareFailed_reachedEndFalse(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber($this->items(1), new \Exception('source down')), null, self::SLICE);

            $this->assertSame([0, 1], $saver->run());
            $this->assertFalse($saver->reachedEnd());
        }

        public function test_run_dryRunStoppedEarlyStillPrintsReport(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber($this->items(3)), null, self::SLICE);

            $this->expectOutputRegex('/Saver->run\(\): finish - 1 OK, 0 Err\./');
            $this->assertSame([1, 0], $saver->run(false, null, 1));
            $this->assertSame([], $saver->stored);
        }

        // ------------------------------------------------------------ import mode

        public function test_importMode_prepareExceptionPropagates(): void
        {
            foreach ([new SourceUnavailable('TRANSPORT', 'down'), new SourceRefused('AUTH', 'no'), new \Exception('bad')] as $failure) {
                $saver = (new RecordingSaver(new ArrayGrabber($this->items(1), $failure), null, self::SLICE))->setImportMode();
                try {
                    $saver->run();
                    $this->fail('expected ' . $failure::class);
                } catch (\Exception $e) {
                    $this->assertSame($failure, $e);
                }
                $this->assertSame([], $saver->errors());
                $this->assertSame(0, $saver->counts()['errors']);
                $this->assertFalse($saver->reachedEnd());
            }
        }

        public function test_importMode_noReportPrinted(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->items(2)), null, self::SLICE))->setImportMode();

            $this->expectOutputString('');
            $this->assertSame([2, 0], $saver->run(false));
            $this->assertSame([], $saver->stored);
            $this->assertSame([], RecordingDb::$log);
        }

        public function test_nonImportMode_unchanged(): void
        {
            // a transport failure is swallowed with its text, the store gets no flags
            $saver = new RecordingSaver(new ArrayGrabber($this->items(1), new SourceUnavailable('TRANSPORT', 'down')), null, self::SLICE);
            $this->assertSame([0, 1], $saver->run());
            $this->assertSame(['grabber->prepare() Error: down'], $this->texts($saver));

            $saver = new RecordingSaver(new ArrayGrabber($this->keyed(['known', 'unknown'])), null, self::SLICE, 'update/insert', '["relation........"]');
            $saver->existing = ['known' => self::ITEM3];
            $this->assertSame([2, 0], $saver->run());
            $this->assertSame([[], []], array_column($saver->stored, 'flags'));
            $this->assertSame([], $saver->newIds());
            $this->assertCount(2, $saver->updatedIds());
        }

        public function test_importMode_finishMessageWithoutLastError(): void
        {
            // the last store error may quote values of the source
            ItemContent::lastErr(1, 'SECRET from the source');
            $import = (new RecordingSaver(new ArrayGrabber($this->items(1)), null, self::SLICE))->setImportMode();
            $import->run();
            $this->assertSame(['AA\IO\Saver->run(): finish - 1 OK, 0 Err.'], $this->texts($import));

            ItemContent::lastErr(1, 'SECRET from the source');
            $plain = new RecordingSaver(new ArrayGrabber($this->items(1)), null, self::SLICE);
            $plain->run();
            $this->assertStringContainsString('SECRET', implode('', $this->texts($plain)), 'outside an import as ever');
        }

        public function test_importMode_countsNewVsUpdatedByKey(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(['known', 'unknown', ''])), null, self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();
            $saver->existing = ['known' => self::ITEM3];

            $this->assertSame([2, 0], $saver->run());
            $this->assertSame(['new' => 1, 'updated' => 1, 'same' => 0, 'skipped' => 1, 'errors' => 0], $saver->counts(), 'an empty key among keyed items is skipped');
            $this->assertSame([self::ITEM3], $saver->updatedIds());
            $this->assertCount(1, $saver->newIds());
            $this->assertNotSame(self::ITEM3, $saver->newIds()[0]);
        }

        /** an import with key fields finds the item by them alone - a column of the source holding an item id
         *  is only data, whatever item it names */
        public function test_keyFields_aColumnWithAnItemId_isNotTheKey(): void
        {
            $rows  = [$this->item('', ['relation........' => 'known', 'Item ID (unpacked_id.....)' => self::ITEM1]), $this->item('', ['relation........' => 'unknown', 'Item ID (unpacked_id.....)' => self::ITEM2])];
            $saver = (new RecordingSaver(new ArrayGrabber($rows), null, self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();
            $saver->existing = ['known' => self::ITEM3];

            $this->assertSame([2, 0], $saver->run());

            $ids = $saver->storedIds();
            $this->assertSame(self::ITEM3, $ids[0]);
            $this->assertNotContains($ids[1], [self::ITEM1, self::ITEM2, self::ITEM3]);
            $this->assertSame(['new' => 1, 'updated' => 1, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
        }

        // ------------------------------------------------------------ an import without a key

        /** @return list<ItemContent> $count items as a CSV file gives them: no id, nothing to find them by */
        private function rows(int $count): array
        {
            return array_map(fn(int $n): ItemContent => $this->item('', ['relation........' => "row $n"]), ($count > 0) ? range(1, $count) : []);
        }

        private function keyless(int $count, string $seed, int $base): RecordingSaver
        {
            return (new RecordingSaver(new ArrayGrabber($this->rows($count)), null, self::SLICE, 'insert', Saver::ID_ROW))->setImportMode()->setRowSeed($seed, $base);
        }

        /** @return list<string> the ids a keyless import of $count rows from row $base stores them under */
        private function rowIds(int $count, string $seed, int $base = 0): array
        {
            $saver = $this->keyless($count, $seed, $base);
            $saver->run();
            return $saver->storedIds();
        }

        /** the id of a row comes from the seed and its place: a step run again stores the rows under the same ids */
        public function test_rowIds_sameSeedAndRow_sameId(): void
        {
            $ids = $this->rowIds(3, 'run-1');

            $this->assertSame($ids, $this->rowIds(3, 'run-1'));
            $this->assertCount(3, array_unique($ids));
            $this->assertSame([true, true, true], array_map('is_long_id', $ids));
            $this->assertSame([], array_intersect($ids, $this->rowIds(3, 'run-2')), 'another run adds its own items');
        }

        /** the next step starts at its offset: its rows get the ids they would get in one long step */
        public function test_rowIds_nextStepContinuesWithoutClash(): void
        {
            $whole = $this->rowIds(5, 'run-1');

            $this->assertSame($whole, [...$this->rowIds(3, 'run-1'), ...$this->rowIds(2, 'run-1', 3)]);
        }

        /** a row whose id is in the database already was stored by a step that died before it was counted:
         *  counted as new, not stored again */
        public function test_rowIds_storedAlready_countedNewNotStoredAgain(): void
        {
            $ids   = $this->rowIds(3, 'run-1');
            $saver = $this->keyless(3, 'run-1', 0);
            $saver->storedBefore = array_slice($ids, 0, 2);

            $this->assertSame([3, 0], $saver->run());

            $this->assertSame([$ids[2]], $saver->storedIds());
            $this->assertSame(['new' => 3, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
            $this->assertSame($ids, $saver->newIds());
            $this->assertSame([self::SLICE], $saver->changedModules());
            $this->assertSame([], $saver->lookups, 'no key to look by');
        }

        /** without a seed a row would get a random id - a step run again would store it twice */
        public function test_rowIds_withoutSeed_refused(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->rows(1)), null, self::SLICE, 'insert', Saver::ID_ROW))->setImportMode();

            $this->expectException(\LogicException::class);
            $saver->run();
        }

        // ------------------------------------------------------------ the item id from a column is the key

        private const ID_COLUMN = 'Item ID (unpacked_id.....)';
        private const OTHER     = '6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c';

        /** a row of an exported file: the id of its item in a column, beside the fields */
        private function idRow(string $id, string $headline = 'Edited'): ItemContent
        {
            return $this->item('', [self::ID_COLUMN => $id, 'headline........' => $headline]);
        }

        /** @param list<ItemContent> $rows */
        private function byItemId(array $rows, string $mode = 'update/insert'): RecordingSaver
        {
            return (new RecordingSaver(new ArrayGrabber($rows), null, self::SLICE, $mode, Saver::ID_ITEM))->setImportMode()->setIdColumn(self::ID_COLUMN);
        }

        public function test_itemId_found_isUpdated(): void
        {
            $saver = $this->byItemId([$this->idRow(self::ITEM1)]);
            $saver->itemSlices = [self::ITEM1 => self::SLICE];

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame([[self::ITEM1, 'update/insert']], array_map(static fn(array $s): array => [$s['id'], $s['mode']], $saver->stored));
            $this->assertSame(['new' => 0, 'updated' => 1, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
            $this->assertSame([self::ITEM1], $saver->updatedIds());
            $this->assertSame([self::ITEM1], $saver->idLookups);
            $this->assertSame([], $saver->lookups, 'no key fields to look by');

            $insertOnly = $this->byItemId([$this->idRow(self::ITEM1)], 'insert');
            $insertOnly->itemSlices = [self::ITEM1 => self::SLICE];
            $this->assertSame([0, 0], $insertOnly->run());
            $this->assertSame([[], 1], [$insertOnly->stored, $insertOnly->counts()['skipped']], 'only new items are inserted');
        }

        /** the id is exact: the bins the key looks in do not hide an item waiting in holding */
        public function test_itemId_foundInHoldingBin_isUpdated(): void
        {
            $saver = $this->byItemId([$this->idRow(self::ITEM1)])->setKeyBins(AA_BIN_ACTIVE);
            $saver->itemSlices = [self::ITEM1 => self::SLICE];

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame([self::ITEM1], $saver->storedIds());
            $this->assertSame(1, $saver->counts()['updated']);
        }

        /** a row whose item was moved to the Trash meanwhile updates it - the row does not say where it
         *  belongs, so it stays in the Trash; it cannot be inserted again under its id anyway */
        public function test_itemId_foundInTrash_isUpdatedAndStaysInTrash(): void
        {
            $saver = $this->byItemId([$this->idRow(self::ITEM1)])->setKeyBins(AA_BIN_ALL & ~AA_BIN_TRASH);
            $saver->itemSlices = [self::ITEM1 => self::SLICE];

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame([[self::ITEM1, 'update/insert']], array_map(static fn(array $s): array => [$s['id'], $s['mode']], $saver->stored));
            $this->assertArrayNotHasKey('status_code.....', $saver->stored[0]['content']->getContent(), 'the bin is not set');
            $this->assertSame(['new' => 0, 'updated' => 1, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
        }

        public function test_itemId_notFound_isInsertedWithIt(): void
        {
            $saver = $this->byItemId([$this->idRow(self::ITEM1)]);

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame([self::ITEM1], $saver->storedIds());
            $this->assertSame([self::ITEM1], $saver->newIds());
            $this->assertSame(['new' => 1, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
        }

        public function test_itemId_notFound_updateOnly_isSkipped(): void
        {
            $saver = $this->byItemId([$this->idRow(self::ITEM1)], 'update');

            $this->assertSame([0, 0], $saver->run());

            $this->assertSame([], $saver->stored);
            $this->assertSame(['new' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 1, 'errors' => 0], $saver->counts());
        }

        /** @return iterable<string, array{string}> ids new_id() never gives: packed, they would end the
         *          string, be a quote or a space MySQL trims */
        public static function idsBreakingTheIdRule(): iterable
        {
            yield '00' => ['1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a00'];
            yield '27' => ['1a1a1a1a1a1a1a1a1a1a1a1a1a1a271a'];
            yield '20 at the end' => ['1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a20'];
        }

        /** such an id is not inserted - but an item stored under it (a marked id) is updated */
        #[DataProvider('idsBreakingTheIdRule')]
        public function test_itemId_notFoundBreakingTheIdRule_isBadId(string $id): void
        {
            $saver = $this->byItemId([$this->idRow($id)]);

            $this->assertSame([0, 1], $saver->run());

            $this->assertSame([], $saver->stored);
            $this->assertSame('BAD_ID', $saver->errors()[0]['code'] ?? null);
            $this->assertSame(1, $saver->counts()['errors']);

            $found = $this->byItemId([$this->idRow($id)]);
            $found->itemSlices = [$id => self::SLICE];
            $this->assertSame([1, 0], $found->run());
            $this->assertSame([$id], $found->storedIds());
        }

        /** a source with an item id twice (a row copied in Excel) would store the item twice, one row
         *  over the other: the second is an error that names the id */
        public function test_itemId_twiceInTheSource_secondIsError(): void
        {
            $saver = $this->byItemId([$this->idRow(self::ITEM1, 'First'), $this->idRow(' ' . strtoupper(self::ITEM1), 'Second'), $this->idRow(self::ITEM2)]);

            $this->assertSame([2, 1], $saver->run());

            $this->assertSame([self::ITEM1, self::ITEM2], $saver->storedIds());
            $this->assertSame(['First'], $saver->stored[0]['content']->getValuesArray('headline........'));
            $this->assertSame('DUPLICATE_ID', $saver->errors()[0]['code'] ?? null);
            $this->assertStringStartsWith('Item 2', $saver->errors()[0]['msg']);
            $this->assertStringContainsString(self::ITEM1, $saver->errors()[0]['msg']);
        }

        /** an item of another slice is never moved here, whatever the store mode */
        public function test_itemId_ofAnotherSlice_isForeignError(): void
        {
            foreach (Mapping::STORE_MODES as $mode) {
                $saver = $this->byItemId([$this->idRow(self::ITEM1)], $mode);
                $saver->itemSlices = [self::ITEM1 => self::OTHER];

                $this->assertSame([0, 1], $saver->run(), $mode);

                $this->assertSame([], $saver->stored, $mode);
                $this->assertSame(['new' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'errors' => 1], $saver->counts(), $mode);
                $this->assertSame('FOREIGN', $saver->errors()[0]['code']);
                $this->assertStringContainsString(self::ITEM1, $saver->errors()[0]['msg']);
                $this->assertStringNotContainsString(self::OTHER, $saver->errors()[0]['msg'], 'the other slice is not named');
            }
        }

        /** @return iterable<string, array{string}> */
        public static function notIds(): iterable
        {
            yield 'empty'       => [''];
            yield 'text'        => ['abc'];
            yield 'short id'    => ['123'];
            yield 'too long'    => [self::ITEM1 . 'a'];
            yield 'not hex'     => [str_repeat('g', 32)];
            yield 'inner space' => ['1a1a1a1a1a1a1a1a 1a1a1a1a1a1a1a1'];
        }

        #[DataProvider('notIds')]
        public function test_itemId_notAnId_isBadIdError(string $value): void
        {
            $saver = $this->byItemId([$this->idRow($value)]);

            $this->assertSame([0, 1], $saver->run());

            $this->assertSame([], $saver->stored);
            $this->assertSame([], $saver->idLookups, 'nothing to look up');
            $this->assertSame('BAD_ID', $saver->errors()[0]['code'] ?? null);
        }

        /** Excel or a hand may change the case of an id or pad it */
        public function test_itemId_upperCaseAndSpaces_areNormalized(): void
        {
            $saver = $this->byItemId([$this->idRow(' ' . strtoupper(self::ITEM1) . "\t")]);
            $saver->itemSlices = [self::ITEM1 => self::SLICE];

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame([self::ITEM1], $saver->idLookups);
            $this->assertSame([self::ITEM1], $saver->storedIds());
        }

        /** without the column every row would be an error of its item */
        public function test_itemId_withoutIdColumn_refused(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber([$this->idRow(self::ITEM1)]), null, self::SLICE, 'update/insert', Saver::ID_ITEM))->setImportMode();

            $this->expectException(\LogicException::class);
            $saver->run();
        }

        public function test_importMode_dryRunCountsToo(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(['known', 'unknown'])), null, self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();
            $saver->existing = ['known' => self::ITEM3];

            $this->assertSame([2, 0], $saver->run(false));
            $this->assertSame(['new' => 1, 'updated' => 1, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
            $this->assertSame([], $saver->changedIds(), 'nothing was stored');
        }

        public function test_counts_skippedByStoreMode(): void
        {
            // found, but the mode only inserts
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(['known', 'unknown'])), null, self::SLICE, 'insert_if_new', '["relation........"]'))->setImportMode();
            $saver->existing = ['known' => self::ITEM3];
            $this->assertSame([1, 0], $saver->run());
            $this->assertSame(['new' => 1, 'updated' => 0, 'same' => 0, 'skipped' => 1, 'errors' => 0], $saver->counts());

            // not found, but the mode only updates
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(['known', 'unknown'])), null, self::SLICE, 'update', '["relation........"]'))->setImportMode();
            $saver->existing = ['known' => self::ITEM3];
            $this->assertSame([1, 0], $saver->run());
            $this->assertSame(['new' => 0, 'updated' => 1, 'same' => 0, 'skipped' => 1, 'errors' => 0], $saver->counts());
        }

        public function test_clearIds_resetsCountsErrorsAndSamples(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(['a', 'b'])), null, self::SLICE, 'update/insert', '["relation........"]'))
                ->setImportMode()
                ->addValidate('{ifeq:{index:relation........}:b:no:1}');
            $saver->run(false);
            $this->assertNotSame([], $saver->errors());
            $this->assertNotSame([], $saver->samples());

            $saver->clear_ids();
            $this->assertSame(['new' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
            $this->assertSame([], $saver->errors());
            $this->assertSame([], $saver->samples());
        }

        public function test_collisions_itemsRepeatingAKeyBeforeThem(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(['a', 'b', 'a', '', 'a', ''])), null, self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();

            $saver->run(false);

            $this->assertSame(2, $saver->collisions(), 'the second and the third a; an empty key is no key');
            $saver->clear_ids();
            $this->assertSame(0, $saver->collisions());
            $saver->run(false);
            $this->assertSame(2, $saver->collisions(), 'clear_ids() forgets the keys too - else all four would repeat');
        }

        public function test_collisions_keyOfTwoFieldsComparedAsAWhole(): void
        {
            $items = [
                $this->item(self::ITEM1, ['relation........' => 'a|b', 'text...........1' => 'c']),
                $this->item(self::ITEM2, ['relation........' => 'a', 'text...........1' => 'b|c']),
                $this->item(self::ITEM3, ['relation........' => 'a', 'text...........1' => 'b|c']),
                $this->item(sprintf('%032x', 4), ['relation........' => 'a', 'text...........1' => 'x']),
            ];
            $saver = (new RecordingSaver(new ArrayGrabber($items), null, self::SLICE, 'update/insert', '["relation........","text...........1"]'))->setImportMode();

            $saver->run(false);

            $this->assertSame(1, $saver->collisions());
        }

        public function test_collisions_onlyInImportMode(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber($this->keyed(['a', 'a'])), null, self::SLICE, 'update/insert', '["relation........"]');

            $saver->run();

            $this->assertSame(0, $saver->collisions());
        }

        public function test_setContext_paramsVisibleInValidationOnly(): void
        {
            // 'update' stores the item as it is - nothing (unlike complete4Insert()) would drop the parameter
            $make = fn() => (new RecordingSaver(new ArrayGrabber($this->items(1)), null, self::SLICE, 'update'))
                ->setImportMode()
                ->addValidate('{ifeq:{index:geo}:CZ:1:0}');

            $saver = $make()->setContext(['geo' => 'CZ']);
            $this->assertSame([1, 0], $saver->run());
            $this->assertArrayNotHasKey('geo', $saver->stored[0]['content']->getContent(), 'the parameter is not stored');

            $saver = $make();
            $this->assertSame([0, 1], $saver->run());
            $this->assertSame(['VALIDATE'], array_column($saver->errors(), 'code'));
        }

        public function test_setContext_skipsFieldsOfTargetSlice(): void
        {
            $this->slice->setFields(new FakeFields(self::SLICE, [$this->field('headline........')]));
            $saver = (new RecordingSaver(new ArrayGrabber([$this->item(self::ITEM1, ['headline........' => 'stored'])]), null, self::SLICE, 'update'))
                ->setImportMode()
                ->addValidate('{ifeq:{index:headline........}:stored:1:no}')
                ->setContext(['headline........' => 'from the job', 'empty' => []]);

            $this->assertSame([1, 0], $saver->run(), 'the validation checks the value that is stored');
            $this->assertSame('stored', $saver->stored[0]['content']->getValue('headline........'));
        }

        public function test_errors_structuredAndCapped(): void
        {
            // outside an import: there an empty key is skipped
            $saver = new RecordingSaver(new ArrayGrabber($this->keyed(array_fill(0, 21, ''))), null, self::SLICE, 'update/insert', '["relation........"]');

            $this->assertSame([0, 21], $saver->run());
            $this->assertCount(Saver::ERRORS_KEPT, $saver->errors(100));
            $this->assertCount(3, $saver->errors(3));
            $this->assertSame(['code' => 'EMPTY_KEY', 'msg' => 'Item 1: key field relation........ is empty'], $saver->errors()[0]);
            $this->assertSame(21, $saver->counts()['errors']);
        }

        public function test_errors_keyValuesShortenedNoValidationOutput(): void
        {
            $key   = "k\x07" . str_repeat('é', 100);
            $items = [
                $this->item(self::ITEM1, ['relation........' => $key, 'headline........' => 'SECRET value from the source']),
                $this->item(self::ITEM2, ['relation........' => 'b']),
            ];
            $saver = (new RecordingSaver(new ArrayGrabber($items), null, self::SLICE, 'update/insert', '["relation........"]'))
                ->setImportMode()
                ->addValidate('{index:headline........}');   // the validation output is source data
            $saver->existing = ['b' => self::ITEM3];
            $saver->refuse   = [self::ITEM3];

            $this->assertSame([0, 2], $saver->run());
            $errors = $saver->errors();
            $this->assertSame(['VALIDATE', 'STORE'], array_column($errors, 'code'));
            $this->assertSame('Item 1 (relation........=k ' . str_repeat('é', 38) . '): the item failed the validation', $errors[0]['msg']);
            $this->assertSame('Item 2 (relation........=b): the item was not stored (failed, or a skipped duplicate)', $errors[1]['msg']);
            foreach ($errors as $error) {
                $this->assertSame(['code', 'msg'], array_keys($error));
                $this->assertStringNotContainsString('SECRET', $error['msg']);
            }
            $this->assertStringNotContainsString('SECRET', $saver->report(2, 'plain'), 'nor in the report of an import');
        }

        public function test_setRedact_masksTheKeyBeforeItIsCut(): void
        {
            // the secret ends past KEY_CHARS: cut first, only its start would be left, which no mask knows
            $key   = 'https://example.cz/data?apikey=sekret4242424242';
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed([$key])), null, self::SLICE, 'update/insert', '["relation........"]'))
                ->setImportMode()
                ->setRedact(static fn(string $text): string => str_replace('sekret4242424242', '***', $text))
                ->addValidate('no');

            $this->assertSame([0, 1], $saver->run());
            $this->assertSame('Item 1 (relation........=https://example.cz/data?apikey=***): the item failed the validation', $saver->errors()[0]['msg']);
        }

        public function test_setRedact_masksSamples(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber([$this->item(self::ITEM1, ['headline........' => 'token sekret42 inside'])]), null, self::SLICE, 'update'))
                ->setImportMode()
                ->setRedact(static fn(string $text): string => str_replace('sekret42', '***', $text));

            $saver->run(false);

            $this->assertSame(['token *** inside'], $saver->samples()[0]['headline........']);
        }

        public function test_setRedact_masksTheNamesInAMessage(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber([$this->item(self::ITEM1, ['headline........' => 'h'])]), null, self::SLICE, 'update/insert', '["sekret42........"]'))
                ->setRedact(static fn(string $text): string => str_replace('sekret42', '***', $text));

            $this->assertSame([0, 1], $saver->run());
            $this->assertSame('Item 1: key field ***........ is empty', $saver->errors()[0]['msg']);
        }

        public function test_run_givesTheCallerItsSliceBack(): void
        {
            \AA::$slice_id = 'outer';
            $saver         = (new RecordingSaver(new ArrayGrabber($this->items(1)), null, self::SLICE, 'update'))
                ->setImportMode()
                ->addValidate('1');

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame('outer', \AA::$slice_id, 'the validation ran in the slice of the item, the caller goes on in its own');
        }

        public function test_errors_keyInInvalidUtf8StaysValid(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(["a\xff\xfeb"])), null, self::SLICE, 'update/insert', '["relation........"]'))
                ->setImportMode()
                ->addValidate('no');

            $this->assertSame([0, 1], $saver->run());
            $this->assertTrue(mb_check_encoding($saver->errors()[0]['msg'], 'UTF-8'));
            $this->assertNotFalse(json_encode($saver->errors()));
        }

        public function test_setContext_emptyValueRaisesNoWarning(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->items(1)), null, self::SLICE, 'update'))
                ->setImportMode()
                ->addValidate('1')
                ->setContext(['empty' => [], 'blank' => '']);

            set_error_handler(static function (int $no, string $msg): never {
                throw new \ErrorException($msg, 0, $no);
            }, E_WARNING | E_NOTICE);
            try {
                $this->assertSame([1, 0], $saver->run());
            } finally {
                restore_error_handler();
            }
        }

        public function test_samples_capped(): void
        {
            $this->slice->setFields(new FakeFields(self::SLICE, [
                $this->field('text...........1', ['input_insert_func' => 'pwd:']),
                $this->field('text...........2', ['input_insert_func' => '2fa']),
                $this->field('secret.........1'),
            ]));
            $items = [];
            for ($i = 1; $i <= 6; $i++) {
                $items[] = $this->item(sprintf('%032x', $i), [
                    'headline........' => str_repeat('é', 500),
                    'abstract........' => 'short',
                    'password........' => 'pwd1',
                    'text...........1' => 'pwd2',
                    'text...........2' => '2fa secret',
                    'secret.........1' => 'api key',
                ]);
            }
            $items[0]->setAaValue('category........', new \AA_Value(range(1, 30)));
            for ($f = 0; $f < 60; $f++) {
                $items[1]->setValue(sprintf('extra%011d', $f), 'x');
            }
            $saver = (new RecordingSaver(new ArrayGrabber($items), null, self::SLICE, 'update'))->setImportMode();

            $this->assertSame([6, 0], $saver->run(false));
            $this->assertCount(Saver::SAMPLES_KEPT, $saver->samples(100));
            $this->assertCount(2, $saver->samples(2));
            $sample = $saver->samples()[0];
            $this->assertSame(['short'], $sample['abstract........']);
            $this->assertSame(Saver::SAMPLE_CHARS, mb_strlen($sample['headline........'][0]));
            $this->assertCount(Saver::SAMPLE_VALUES, $sample['category........']);
            $this->assertArrayNotHasKey('id..............', $sample, 'packed ids are binary');
            $this->assertArrayNotHasKey('password........', $sample);
            $this->assertArrayNotHasKey('text...........1', $sample, 'a field stored by the pwd inserter');
            $this->assertArrayNotHasKey('text...........2', $sample, 'a 2FA secret');
            $this->assertArrayNotHasKey('secret.........1', $sample, 'a secret field');
            $this->assertCount(Saver::SAMPLE_FIELDS, $saver->samples()[1]);
            $this->assertNotFalse(json_encode($saver->samples()));

            // a real run keeps none
            $saver = (new RecordingSaver(new ArrayGrabber($this->items(2)), null, self::SLICE, 'update'))->setImportMode();
            $saver->run();
            $this->assertSame([], $saver->samples());
        }

        public function test_samples_onlyInImportMode(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber($this->items(2)), null, self::SLICE);

            $this->expectOutputRegex('/finish - 2 OK/');
            $saver->run(false);
            $this->assertSame([], $saver->samples());
        }

        // ------------------------------------------------------------ empty key in an import

        /** the key from geo only for a territory the slice knows - any other gives an empty key */
        private function territoryKey(): array
        {
            return ['relation........' => new \AA_Transformation_Value(['new_flag' => 'u', 'new_content' => '{ifeq:{index:geo}{index:territory}:CZ0100T:R1}'])];
        }

        /** an item whose values have their flags, as a grabber gives them - a transformation reads the flag */
        private function sourceItem(string $id, array $values): ItemContent
        {
            $content = new ItemContent();
            $content->setItemID($id);
            foreach ($values + ['relation........' => ''] as $field_id => $value) {
                $content->setAaValue($field_id, new AA_Value($value, 0));
            }
            return $content;
        }

        /** @param list<string> $geos */
        private function territorySaver(array $geos): RecordingSaver
        {
            $items = [];
            foreach ($geos as $i => $geo) {
                $items[] = $this->sourceItem(sprintf('%032x', $i + 1), ['geo' => $geo, 'territory' => 'T', 'headline........' => 'not read by the key']);
            }
            return (new RecordingSaver(new ArrayGrabber($items), $this->territoryKey(), self::SLICE, 'update/insert', '["relation........"]'))
                ->setImportMode()
                ->setContext(['territory' => 'T']);
        }

        public function test_emptyKey_skippedWithSample(): void
        {
            $saver = $this->territorySaver(['CZ0100', 'CZ9999']);

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame(['new' => 1, 'updated' => 0, 'same' => 0, 'skipped' => 1, 'errors' => 0], $saver->counts());
            $this->assertSame([], $saver->errors());
            $this->assertSame(1, $saver->emptyKeys());
            $this->assertSame([['geo' => 'CZ9999']], $saver->emptyKeySamples(), 'the source field the key row names; not the job parameter, not other fields');
            $this->assertTrue($saver->keyed());
        }

        public function test_emptyKey_allRowsSkipped_theCallerDecides(): void
        {
            // a job may span several Savers: only the run sees that none of its items had a key
            $saver = $this->territorySaver(['CZ9998', 'CZ9999']);

            $this->assertSame([0, 0], $saver->run());
            $this->assertSame(['new' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 2, 'errors' => 0], $saver->counts());
            $this->assertSame([], $saver->errors());
            $this->assertSame(2, $saver->emptyKeys());
            $this->assertFalse($saver->keyed());
        }

        public function test_emptyKey_keepsNoListPerItem(): void
        {
            $saver = $this->territorySaver(array_fill(0, 300, 'CZ9999'));

            $saver->run();

            $this->assertSame(300, $saver->emptyKeys());
            foreach ((new \ReflectionObject($saver))->getProperties() as $prop) {
                $value = $prop->getValue($saver);
                if (is_array($value)) {
                    $this->assertLessThanOrEqual(Saver::EMPTY_KEYS_KEPT, count($value), $prop->getName());
                }
            }
        }

        /** @return list<string> the fields keySource() samples of an item with $fields, key by $expression */
        private function sampledBy(string $expression, array $fields): array
        {
            return array_keys($this->sampleOf($expression, $fields));
        }

        /** @param array<string, string> $fields
         *  @return array<string, string> */
        private function sampleOf(string $expression, array $fields): array
        {
            $t13s  = ['relation........' => new \AA_Transformation_Value(['new_flag' => 'u', 'new_content' => $expression])];
            $saver = (new RecordingSaver(new ArrayGrabber([$this->sourceItem(self::ITEM1, $fields)]), $t13s, self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();
            $saver->run();
            return $saver->emptyKeySamples()[0];
        }

        public function test_emptyKey_sampleOnlyFieldsTheExpressionReads(): void
        {
            $fields = ['Kód obce' => '', 'Kód' => 'x', 'obce' => 'x', 'index' => 'x', 'ifset' => 'x', 'geo' => 'x', 'gid' => 'x', 'headline........' => 'x'];

            $this->assertSame(['Kód obce'], $this->sampledBy('{ifset:{index:Kód obce}:x}', $fields), 'a name with a space; not its words, the command or the text');
            $this->assertEqualsCanonicalizing(['geo', 'gid'], $this->sampledBy('{ifeq:{index:geo:0}:{gid}::}', $fields), '{index:name:…} and {name}');
        }

        public function test_emptyKey_sampleOfANameWithAColon(): void
        {
            $fields = ['Datum: od' => '', 'Datum#' => 'x', 'Datum' => 'x', 'geo' => 'x'];

            $this->assertSame(['Datum: od'], $this->sampledBy('{ifset:{index:Datum#: od}:x}', $fields), 'written #: in the expression');
            $this->assertSame(['Datum: od'], $this->sampledBy('{ifset:{index:Datum#: od:0}:x}', $fields), 'with a parameter after it');
        }

        public function test_emptyKey_secretLookingNameShowsNoValue(): void
        {
            foreach (['api_token', 'Password', 'apikey', 'client_secret', 'user_pwd', 'heslo', 'credentials', 'cookie', 'session_id', 'jwt', 'bearer', 'access_key'] as $name) {
                $this->assertSame([$name => '***', 'geo' => 'x'], $this->sampleOf("{ifeq:{index:$name}{index:geo}:ok:}", [$name => 'x', 'geo' => 'x']), $name);
            }
            $this->assertSame(['token' => '', 'geo' => 'x'], $this->sampleOf('{ifeq:{index:token}{index:geo}:ok:}', ['token' => '', 'geo' => 'x']), 'an empty one may be the cause');
        }

        /** a word that only begins as a secret's name is no secret: the author of an AA export, a credit, a secretary */
        public function test_emptyKey_authorOrAuthTokenByTheWord(): void
        {
            foreach (['auth', 'Authorization', 'oauth_token', 'X-Auth-Token', 'AuthToken', 'passwd', 'Authentication', 'AuthenticationKey', 'authenticate_hash'] as $name) {
                $this->assertSame([$name => '***', 'geo' => 'x'], $this->sampleOf("{ifeq:{index:$name}{index:geo}:ok:}", [$name => 'x', 'geo' => 'x']), $name);
            }
            foreach (['Author (created_by......)', 'Authority', 'Authentic', 'Authenticity', 'Credit', 'Secretary'] as $name) {
                $this->assertSame([$name => 'x', 'geo' => 'x'], $this->sampleOf('{ifeq:{index:' . str_replace(':', '#:', $name) . "}{index:geo}:ok:}", [$name => 'x', 'geo' => 'x']), $name);
            }
        }

        public function test_emptyKey_replaceAndSetflagReadTheKeyFieldItself(): void
        {
            foreach ([
                // a territory name the table lacks: the catch-all row gives an empty key
                [new \AA_Transformation_Translate(['new_flag' => 'u', 'translation' => "Praha:CZ0100\n:regexp:/.*/:"]), 'Brno'],
                [new \AA_Transformation_Replace(['searchpattern' => 'CZ', 'replacestring' => '']), 'CZ'],
                [new \AA_Transformation_Setflag(['new_flag' => 't']), ' '],
            ] as [$t13n, $value]) {
                $items = [$this->sourceItem(self::ITEM1, ['relation........' => $value, 'geo' => 'x'])];
                // built into a new item, as an import does: the source keeps the value the key came from
                $grabber = new class ($items) extends ArrayGrabber {
                    public function isDirectfill(): bool
                    {
                        return false;
                    }
                };
                $saver = (new RecordingSaver($grabber, ['relation........' => $t13n], self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();

                $saver->run();

                $this->assertSame([['relation........' => $value]], $saver->emptyKeySamples(), $t13n::class);
            }
        }

        public function test_emptyKey_nonUtf8FieldNameRaisesNoWarning(): void
        {
            set_error_handler(static function (int $no, string $msg): never {
                throw new \ErrorException($msg, 0, $no);
            });
            try {
                $this->assertSame(['geo'], $this->sampledBy('{ifeq:{index:geo}:never:1}', ["\xffgeo" => 'x', 'geo' => 'x']), 'a source field name');
            } finally {
                restore_error_handler();
            }
        }

        public function test_emptyKey_outsideImportUnchanged(): void
        {
            $items = [$this->sourceItem(self::ITEM1, ['geo' => 'CZ0100', 'territory' => 'T']), $this->sourceItem(self::ITEM2, ['geo' => 'CZ9999', 'territory' => 'T'])];
            $saver = new RecordingSaver(new ArrayGrabber($items), $this->territoryKey(), self::SLICE, 'update/insert', '["relation........"]');

            $this->assertSame([1, 1], $saver->run());
            $this->assertSame(['new' => 0, 'updated' => 1, 'same' => 0, 'skipped' => 0, 'errors' => 1], $saver->counts());
            $this->assertContains('AA\IO\Saver->run(): key condition empty for relation........', $this->texts($saver));
            $this->assertSame(0, $saver->emptyKeys());
            $this->assertSame([], $saver->emptyKeySamples());
        }

        public function test_emptyKey_samplesCappedAndShortened(): void
        {
            $saver = $this->territorySaver(['CZ0100', ...array_fill(0, Saver::EMPTY_KEYS_KEPT + 5, str_repeat('é', 500))]);

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame(Saver::EMPTY_KEYS_KEPT + 5, $saver->emptyKeys());
            $this->assertCount(Saver::EMPTY_KEYS_KEPT, $saver->emptyKeySamples(100));
            $this->assertCount(3, $saver->emptyKeySamples(3));
            $this->assertSame(Saver::SAMPLE_CHARS, mb_strlen($saver->emptyKeySamples()[0]['geo']));
        }

        public function test_emptyKey_sampleRedacted(): void
        {
            // the secret ends past SAMPLE_CHARS: masked before the value is cut
            $saver = $this->territorySaver(['CZ0100', str_repeat('x', 190) . 'apikey=sekret4242424242'])
                ->setRedact(static fn(string $text): string => str_replace('sekret4242424242', '***', $text));

            $saver->run();

            $this->assertSame(str_repeat('x', 190) . 'apikey=***', $saver->emptyKeySamples()[0]['geo']);
        }

        public function test_emptyKey_copiedFieldIsTheSample(): void
        {
            $t13s  = ['relation........' => new \AA_Transformation_CopyField(['field2copy' => 'Kód obce'])];
            $items = [$this->sourceItem(self::ITEM1, ['Kód obce' => 'R1']), $this->sourceItem(self::ITEM2, ['Kód obce' => ' ', 'Kód' => 'not this one'])];
            $saver = (new RecordingSaver(new ArrayGrabber($items), $t13s, self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();

            $saver->run();

            $this->assertSame([['Kód obce' => ' ']], $saver->emptyKeySamples());
        }

        public function test_clearIds_resetsEmptyKeys(): void
        {
            $saver = $this->territorySaver(['CZ0100', 'CZ9999']);
            $saver->run();

            $saver->clear_ids();

            $this->assertSame([0, []], [$saver->emptyKeys(), $saver->emptyKeySamples()]);
            $this->assertFalse($saver->keyed());
        }

        public function test_importMode_storeItemWithoutCacheInvalidation(): void
        {
            $saver = (new RecordingSaver(new ArrayGrabber($this->items(2)), null, self::SLICE))->setImportMode();

            $this->assertSame([2, 0], $saver->run());
            $this->assertSame([self::IMPORT_FLAGS, self::IMPORT_FLAGS], array_column($saver->stored, 'flags'));
        }

        // ------------------------------------------------------------ items the import finds unchanged

        /**
         * An import of source rows [key, value] built into new items, as Run does: relation from key,
         * text...........1 from val. Key "known" finds ITEM3.
         * @param list<array{string, string|list<string>}> $rows
         * @param array<string, \AA_Transformation>        $more  further transformations
         * @param array<string, string>                    $extra further source fields of each row
         * @param int                                      $flag  of the val values
         */
        private function importSaver(array $rows, array $more = [], array $extra = [], int $flag = 0, string $mode = 'update/insert'): RecordingSaver
        {
            $items = [];
            foreach ($rows as $i => $row) {
                [$key, $value] = $row;
                // a third value of the row is its column "posted"
                $item = $this->sourceItem(sprintf('%032x', $i + 1), ['key' => $key, 'val' => $value] + (isset($row[2]) ? ['posted' => $row[2]] : []) + $extra);
                $item->setAaValue('val', new AA_Value($value, $flag));
                $items[] = $item;
            }
            $grabber = new class ($items) extends ArrayGrabber {
                public function isDirectfill(): bool
                {
                    return false;
                }
            };
            $t13s  = [
                'relation........' => new \AA_Transformation_CopyField(['field2copy' => 'key']),
                'text...........1' => new \AA_Transformation_CopyField(['field2copy' => 'val']),
            ] + $more;
            $saver = (new RecordingSaver($grabber, $t13s, self::SLICE, $mode, '["relation........"]'))->setImportMode();
            $saver->existing = ['known' => self::ITEM3];
            return $saver;
        }

        /** ITEM3 as stored: the mapped fields with $value, and a field the mapping does not set */
        private static function storedItem3(array $value): array
        {
            return [self::ITEM3 => ['relation........' => ['known'], 'text...........1' => $value, 'headline........' => ['not mapped']]];
        }

        public function test_importMode_unchangedItemNotStored(): void
        {
            $saver          = $this->importSaver([['known', '9.4'], ['unknown', '1']]);
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame(['new' => 1, 'updated' => 0, 'same' => 1, 'skipped' => 0, 'errors' => 0], $saver->counts());
            $this->assertNotContains(self::ITEM3, $saver->storedIds());
            $this->assertSame([], $saver->updatedIds());
        }

        public function test_importMode_allUnchanged_noSliceTouched(): void
        {
            $saver          = $this->importSaver([['known', '9.4']]);
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([0, 0], $saver->run());
            $this->assertSame([], $saver->stored);
            $this->assertSame([[], []], [$saver->changedIds(), $saver->changedModules()], 'nothing to invalidate, nothing written');
        }

        /** @return array<string, array{string|list<string>, list<string>}> incoming value, stored value */
        public static function changedValues(): array
        {
            return [
                'another value'             => ['9.5', ['9.4']],
                'the same number written otherwise' => ['9.4', ['9.40']],
                'a value more stored'       => ['9.4', ['9.4', '1']],
                'a second value differs'    => [['9.4', '2'], ['9.4', '1']],
                'none stored'               => ['9.4', []],
            ];
        }

        /** @param string|list<string> $incoming  @param list<string> $stored */
        #[DataProvider('changedValues')]
        public function test_importMode_changedValueStored(string|array $incoming, array $stored): void
        {
            $saver          = $this->importSaver([['known', $incoming]]);
            $saver->current = self::storedItem3($stored);

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame([self::ITEM3], $saver->storedIds());
            $this->assertSame(['new' => 0, 'updated' => 1, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
        }

        /** an item the key finds is stored in the store mode with the mapped fields only - the others stay as stored */
        #[DataProvider('updatingStoreModes')]
        public function test_importMode_foundItem_storedInTheStoreModeWithTheMappedFieldsOnly(string $mode): void
        {
            $saver          = $this->importSaver([['known', '9.5']], mode: $mode);
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame([[self::ITEM3, $mode, self::IMPORT_FLAGS]], array_map(static fn(array $s): array => [$s['id'], $s['mode'], $s['flags']], $saver->stored));
            $content = $saver->stored[0]['content'];
            $this->assertSame(['9.5'], $content->getValuesArray('text...........1'));
            $this->assertSame(['known'], $content->getValuesArray('relation........'));
            $this->assertSame([], array_intersect(['headline........', 'status_code.....', 'publish_date....', 'display_count...'], array_keys($content->getContent())), 'not completed for an insert');
        }

        /** @return array<string, array{string}> */
        public static function updatingStoreModes(): array
        {
            return ['update/insert' => ['update/insert'], 'update' => ['update']];
        }

        /** an empty value of a mapped field replaces the stored one */
        public function test_importMode_foundItem_emptyValueReplacesTheStoredOne(): void
        {
            $saver          = $this->importSaver([['known', '']]);
            $saver->current = self::storedItem3(['9.4']);

            $saver->run();

            $this->assertSame([self::ITEM3], $saver->storedIds());
            $this->assertSame([''], $saver->stored[0]['content']->getValuesArray('text...........1'));
        }

        /** an item the key does not find is stored in the store mode, not completed for an insert - storeItem() inserts it */
        public function test_importMode_newItem_storedInTheStoreMode(): void
        {
            $saver = $this->importSaver([['unknown', '1']]);

            $saver->run();

            $this->assertSame(['update/insert'], array_column($saver->stored, 'mode'));
            $this->assertArrayNotHasKey('status_code.....', $saver->stored[0]['content']->getContent());
        }

        /** a feed stores the item the key finds in the store mode, with the flags of storeItem() */
        public function test_nonImport_foundItem_storedInTheStoreMode(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber($this->keyed(['known'])), null, self::SLICE, 'update/insert', '["relation........"]');
            $saver->existing = ['known' => self::ITEM3];

            $saver->run();

            $this->assertSame([[self::ITEM3, 'update/insert', []]], array_map(static fn(array $s): array => [$s['id'], $s['mode'], $s['flags']], $saver->stored));
        }

        // ------------------------------------------------------------ how an item the key finds is updated

        /** an empty value does not overwrite: only the filled ones are compared and stored */
        public function test_updateMode_filled_emptyValueKeepsTheStoredOne(): void
        {
            $saver          = $this->importSaver([['known', '']])->setUpdateMode('update_filled');
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([0, 0], $saver->run());
            $this->assertSame([[], 1], [$saver->stored, $saver->counts()['same']], 'the key holds what is stored, the rest is empty');

            $more           = ['headline........' => new \AA_Transformation_CopyField(['field2copy' => 'title'])];
            $saver          = $this->importSaver([['known', '']], $more, ['title' => 'New'])->setUpdateMode('update_filled');
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame([[self::ITEM3, 'update_filled']], array_map(static fn(array $s): array => [$s['id'], $s['mode']], $saver->stored), 'storeItem() drops the empty value');
            $this->assertSame(1, $saver->counts()['updated']);
        }

        public function test_updateMode_add_addsBesideTheStored(): void
        {
            $saver          = $this->importSaver([['known', '2']])->setUpdateMode('add');
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame([[self::ITEM3, 'add']], array_map(static fn(array $s): array => [$s['id'], $s['mode']], $saver->stored));
            $content = $saver->stored[0]['content'];
            $this->assertSame(['2'], $content->getValuesArray('text...........1'));
            $this->assertArrayNotHasKey('relation........', $content->getContent(), 'the key is there already - added, it would be there twice');
            $this->assertSame(1, $saver->counts()['updated']);
        }

        public function test_updateMode_add_allAlreadyThere_isSame(): void
        {
            $saver          = $this->importSaver([['known', ['1', '9.4']]])->setUpdateMode('add');
            $saver->current = self::storedItem3(['9.4', '1']);

            $this->assertSame([0, 0], $saver->run());
            $this->assertSame([[], 1], [$saver->stored, $saver->counts()['same']]);
        }

        /** storeItem() adds every value it gets: those the item has already are left out */
        public function test_updateMode_add_partlyChangedRow_storesOnlyTheNewValues(): void
        {
            $saver          = $this->importSaver([['known', ['9.4', '2', '3']]])->setUpdateMode('add');
            $saver->current = self::storedItem3(['9.4']);

            $saver->run();

            $this->assertSame(['2', '3'], $saver->stored[0]['content']->getValuesArray('text...........1'));
        }

        /** an empty cell adds nothing: no empty value beside the stored ones, no update */
        public function test_updateMode_add_emptyValue_addsNothing(): void
        {
            $saver          = $this->importSaver([['known', '']])->setUpdateMode('add');
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([0, 0], $saver->run());
            $this->assertSame([[], 1], [$saver->stored, $saver->counts()['same']]);

            $saver          = $this->importSaver([['known', ['', '2', ' ']]])->setUpdateMode('add');
            $saver->current = self::storedItem3(['9.4']);

            $saver->run();

            $this->assertSame(['2'], $saver->stored[0]['content']->getValuesArray('text...........1'));
        }

        /** the date of posting the import maps is stored as the data give it - storeItem() is told so by its sixth
         *  flag - when the user of the run may set it (setGivenPostDate()); a cell that is no time keeps the stored
         *  date of an item found, a new item gets the time of the run. The dry run shows what the run stores */
        public function test_importMode_postDate_givenStoredByWhoMaySetIt(): void
        {
            $this->overwriteSlice();
            $more = ['post_date.......' => new \AA_Transformation_CopyField(['field2copy' => 'posted'])];
            foreach (['update', 'update_filled', 'overwrite'] as $mode) {
                $saver          = $this->importSaver([['known', '9.5', '1796643211'], ['unknown', '1', '1796643211']], $more)->setUpdateMode($mode)->setGivenPostDate();
                $saver->current = self::storedTrashedItem3();

                $this->assertSame([2, 0], $saver->run(), $mode);
                $this->assertSame([true, true], array_map(static fn(array $s): bool => $s['flags'][5] ?? false, $saver->stored), "$mode: the given date is stored");
                $this->assertSame([['1796643211'], ['1796643211']], array_map(static fn(array $s): array => $s['content']->getValuesArray('post_date.......'), $saver->stored), $mode);

                foreach (['', '7. 12. 2026', '0', '-5'] as $cell) {
                    $saver          = $this->importSaver([['known', '9.5', $cell], ['unknown', '1', $cell]], $more)->setUpdateMode($mode)->setGivenPostDate();
                    $saver->current = self::storedTrashedItem3();

                    $saver->run();
                    foreach ($saver->stored as $n => $stored) {
                        $this->assertArrayNotHasKey('post_date.......', $stored['content']->getContent(), "$mode, '$cell', item $n: no time - the stored date or that of the run");
                    }
                }
            }

            foreach ([true, false] as $may) {
                $dry = $this->importSaver([['known', '9.5', '7. 12. 2026'], ['unknown', '1', '1796643211']], $more)->setGivenPostDate($may);
                $dry->current = self::storedTrashedItem3();
                $dry->run(false);
                $this->assertArrayNotHasKey('post_date.......', $dry->samples()[0], 'the dry run shows no date to store');
                $this->assertArrayNotHasKey('post_date.......', $dry->pairs()[0]['result'], 'nor its result of the row');
                $this->assertSame($may ? ['1796643211'] : null, $dry->samples()[1]['post_date.......'] ?? null, 'a time, when the user may set it');
            }
        }

        /** whoever may not set the date of posting (an editor uploading a file) imports none: an item found keeps
         *  its date, a new one gets the time of the run - storeItem() is not told to keep a given one */
        public function test_importMode_postDate_ofWhoMayNotSetIt_isLeftOut(): void
        {
            $this->overwriteSlice();
            $more = ['post_date.......' => new \AA_Transformation_CopyField(['field2copy' => 'posted'])];
            foreach (['update', 'overwrite'] as $mode) {
                $saver          = $this->importSaver([['known', '9.5', '1000'], ['unknown', '1', '1000']], $more)->setUpdateMode($mode);
                $saver->current = self::storedTrashedItem3();

                $this->assertSame([2, 0], $saver->run(), $mode);
                $this->assertSame([false, false], array_map(static fn(array $s): bool => $s['flags'][5] ?? false, $saver->stored), $mode);
                foreach ($saver->stored as $stored) {
                    $this->assertArrayNotHasKey('post_date.......', $stored['content']->getContent(), $mode);
                }
            }
        }

        /** a field of "now" other than the date of posting - the date of the last edit - is stamped by the store
         *  as ever: the import leaves it to storeItem(), whatever the data give */
        public function test_importMode_otherNowField_leftToTheStore(): void
        {
            $this->overwriteSlice();
            $saver          = $this->importSaver([['known', '9.5', '1000']], ['date...........1' => new \AA_Transformation_CopyField(['field2copy' => 'posted'])])->setGivenPostDate();
            $saver->current = self::storedTrashedItem3();
            $saver->run();

            $this->assertSame(['1000'], $saver->stored[0]['content']->getValuesArray('date...........1'), 'storeItem() stamps it - only the date of posting is kept');
        }

        /** the slice of the overwrite tests: the mapped fields, one the mapping does not set, a password, a secret and fields of the item table */
        private function overwriteSlice(): void
        {
            // what complete4Insert() reads of a field
            $full  = ['required' => 0, 'input_help' => '', 'input_morehlp' => '', 'html_show' => 0, 'html_default' => 0, 'input_default' => 'txt:'];
            $field = fn(string $id, string $name): AA_Field => $this->field($id, ['name' => $name] + $full);
            $item  = fn(string $id, string $column, string $insert = 'qte'): AA_Field => $this->field($id, ['name' => $id, 'in_item_tbl' => $column, 'text_stored' => 0, 'input_insert_func' => $insert] + $full);
            $this->slice->setFields(new FakeFields(self::SLICE, [
                $field('relation........', 'Relation'),
                $field('text...........1', 'Price'),
                $field('headline........', 'Headline'),
                $field('secret.........1', 'Secret'),
                $field('created_by......', 'Author'),
                $field('e_posted_by.....', 'Author`s e-mail'),
                $this->field('password........', ['name' => 'Password', 'input_insert_func' => 'pwd:'] + $full),
                $item('status_code.....', 'status_code'),
                $item('publish_date....', 'publish_date'),
                $item('expiry_date.....', 'expiry_date'),
                $item('display_count...', 'display_count'),
                $item('posted_by.......', 'posted_by', 'uid'),
                $item('post_date.......', 'post_date', 'now'),
                $this->field('date...........1', ['name' => 'Changed', 'text_stored' => 0, 'input_insert_func' => 'now'] + $full),
            ]));
        }

        /** ITEM3 in the Trash, published and seen long ago, with a secret */
        private static function storedTrashedItem3(): array
        {
            return [self::ITEM3 => self::storedItem3(['9.4'])[self::ITEM3] + [
                'secret.........1' => ['s3cr3t'],
                'created_by......' => ['Jiří Řezníček'],
                'e_posted_by.....' => ['jiri@example.org'],
                'password........' => ['$2y$10$hash'],
                'status_code.....' => ['3'],
                'publish_date....' => ['1700000000'],
                'expiry_date.....' => ['1900000000'],
                'display_count...' => ['42'],
                'posted_by.......' => ['author'],
                'post_date.......' => ['1600000000'],
            ]];
        }

        /** the item is completed as for an insert - a field the import does not fill is cleared - and stored by
         *  storeItem('update'): its "overwrite" would delete the password and rewrite the bin and the counts */
        public function test_updateMode_overwrite_completesForInsertAndStores(): void
        {
            $this->overwriteSlice();
            $saver          = $this->importSaver([['known', '9.5']])->setUpdateMode('overwrite');
            $saver->current = self::storedTrashedItem3();

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame([[self::ITEM3, 'update']], array_map(static fn(array $s): array => [$s['id'], $s['mode']], $saver->stored));
            $content = $saver->stored[0]['content'];
            $this->assertSame(['9.5'], $content->getValuesArray('text...........1'));
            $this->assertArrayHasKey('headline........', $content->getContent(), 'completed');
            $this->assertSame('', trim(implode('', $content->getValuesArray('headline........'))), 'not "not mapped" any more');
            $this->assertSame(['new' => 0, 'updated' => 1, 'same' => 0, 'skipped' => 0, 'errors' => 0], $saver->counts());
        }

        /** the bin, the dates, the counts and the author are no fields the user filled: the found item keeps them,
         *  and a password or a secret is not touched - left out, storeItem('update') leaves them as stored */
        public function test_updateMode_overwrite_keepsTheBinDatesAndCountsOfTheFoundItem(): void
        {
            $this->overwriteSlice();
            $saver          = $this->importSaver([['known', '9.5']])->setUpdateMode('overwrite');
            $saver->current = self::storedTrashedItem3();

            $saver->run();

            $content = $saver->stored[0]['content'];
            // a copied value would not do: the inserters of the author and the date of posting write the user and now
            $kept = ['status_code.....', 'publish_date....', 'expiry_date.....', 'display_count...', 'posted_by.......', 'post_date.......', 'secret.........1', 'password........'];
            $this->assertSame([], array_intersect($kept, array_keys($content->getContent())), 'left as stored');
            $this->assertSame('update', $saver->stored[0]['mode']);
        }

        /** a field of the item table the import fills is changed */
        public function test_updateMode_overwrite_mappedItemTableField_isChanged(): void
        {
            $this->overwriteSlice();
            $more           = ['status_code.....' => new \AA_Transformation_CopyField(['field2copy' => 'bin']), 'publish_date....' => new \AA_Transformation_CopyField(['field2copy' => 'pub'])];
            $saver          = $this->importSaver([['known', '9.5']], $more, ['bin' => '1', 'pub' => '1764547200'])->setUpdateMode('overwrite');
            $saver->current = self::storedTrashedItem3();

            $saver->run();

            $content = $saver->stored[0]['content'];
            $this->assertSame(['1'], array_map('strval', $content->getValuesArray('status_code.....')));
            $this->assertSame(['1764547200'], $content->getValuesArray('publish_date....'));
            $this->assertArrayNotHasKey('expiry_date.....', $content->getContent(), 'not filled: left as stored');
        }

        /** an empty cell of a mapped item table field is no value: the found item keeps its bin and dates - an
         *  overwrite never publishes an item from Holding by accident; a value given still wins */
        public function test_updateMode_overwrite_emptyMappedBinCell_keepsTheFoundBin(): void
        {
            $this->overwriteSlice();
            $more           = ['status_code.....' => new \AA_Transformation_CopyField(['field2copy' => 'bin']), 'publish_date....' => new \AA_Transformation_CopyField(['field2copy' => 'pub'])];
            $saver          = $this->importSaver([['known', '9.5']], $more, ['bin' => ' ', 'pub' => '1764547200'])->setUpdateMode('overwrite');
            $saver->current = self::storedTrashedItem3();

            $this->assertSame([1, 0], $saver->run());

            $content = $saver->stored[0]['content'];
            $this->assertArrayNotHasKey('status_code.....', $content->getContent(), 'left as stored');
            $this->assertSame(['1764547200'], $content->getValuesArray('publish_date....'));
        }

        /** the author of the item - the name and the e-mail the editor typed - stays unless the import gives one:
         *  not mapped, or mapped with an empty cell, it is left as stored */
        public function test_updateMode_overwrite_keepsTheAuthorUnlessFilled(): void
        {
            $this->overwriteSlice();
            $more = ['created_by......' => new \AA_Transformation_CopyField(['field2copy' => 'author'])];
            foreach (['not mapped' => [[], []], 'empty cell' => [$more, ['author' => ' ']]] as $case => [$t13s, $extra]) {
                $saver          = $this->importSaver([['known', '9.5']], $t13s, $extra)->setUpdateMode('overwrite');
                $saver->current = self::storedTrashedItem3();

                $saver->run();

                $content = $saver->stored[0]['content'];
                $this->assertArrayNotHasKey('created_by......', $content->getContent(), $case);
                $this->assertArrayNotHasKey('e_posted_by.....', $content->getContent(), $case);
            }

            $saver          = $this->importSaver([['known', '9.5']], $more, ['author' => 'Zdeněk Ňuňka'])->setUpdateMode('overwrite');
            $saver->current = self::storedTrashedItem3();
            $saver->run();
            $this->assertSame(['Zdeněk Ňuňka'], $saver->stored[0]['content']->getValuesArray('created_by......'), 'a value given wins');
        }

        /** the fields the import does not fill are cleared - the item is not the same even when the mapped ones are */
        public function test_updateMode_overwrite_neverSame(): void
        {
            $this->overwriteSlice();
            $saver          = $this->importSaver([['known', '9.4']])->setUpdateMode('overwrite');
            $saver->current = self::storedTrashedItem3();

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame([[self::ITEM3], 0], [$saver->storedIds(), $saver->counts()['same']]);
        }

        /** the update mode is for an item found: a new one is stored as ever */
        #[DataProvider('updateModes')]
        public function test_updateMode_notFoundItem_isInsertedAsEver(string $mode): void
        {
            $saver = $this->importSaver([['unknown', '1']])->setUpdateMode($mode);

            $this->assertSame([1, 0], $saver->run());

            $this->assertSame(['update/insert'], array_column($saver->stored, 'mode'));
            $this->assertArrayNotHasKey('status_code.....', $saver->stored[0]['content']->getContent());
            $this->assertSame(1, $saver->counts()['new']);
        }

        /** @return array<string, array{string}> */
        public static function updateModes(): array
        {
            return ['update' => ['update'], 'update_filled' => ['update_filled'], 'add' => ['add'], 'overwrite' => ['overwrite']];
        }

        /** "update" and none are the same: the store mode decides as ever */
        public function test_updateMode_update_isTheStoreMode(): void
        {
            $saver          = $this->importSaver([['known', '9.5']])->setUpdateMode('update');
            $saver->current = self::storedItem3(['9.4']);

            $saver->run();

            $this->assertSame(['update/insert'], array_column($saver->stored, 'mode'));

            $none          = $this->importSaver([['known', '9.5']])->setUpdateMode('');
            $none->current = self::storedItem3(['9.4']);
            $none->run();
            $this->assertSame(['update/insert'], array_column($none->stored, 'mode'), 'none is "update"');
        }

        // ------------------------------------------------------------ silent

        /** a silent import feeds nothing on, fires no events and keeps the date of the last edit - a new item and a found one */
        public function test_silent_storesWithoutFeedAndEvents(): void
        {
            $saver          = $this->importSaver([['known', '9.5'], ['unknown', '1']])->setSilent();
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([2, 0], $saver->run());

            $this->assertSame([[false, false, false, false, true, false], [false, false, false, false, true, false]], array_column($saver->stored, 'flags'));
            $this->assertSame(['update/insert', 'update/insert'], array_column($saver->stored, 'mode'));
        }

        /** storeItem() without events keeps the soft cache: the next row would read what was there before the store */
        public function test_silent_clearsTheSoftCacheAfterEachStore(): void
        {
            $saver = $this->importSaver([['unknown', '1']])->setSilent();
            \AA::Contentcache()->set('silent-test', 'before');

            $saver->run();

            $this->assertFalse(\AA::Contentcache()->get('silent-test'));
        }

        /** without the switch an import stores as ever - storeItem() does the events, the feeding and the cache */
        public function test_silent_off_storesAsEver(): void
        {
            foreach ([false, null] as $silent) {
                $saver = $this->importSaver([['unknown', '1']]);
                if ($silent === false) {
                    $saver->setSilent(false);
                }
                \AA::Contentcache()->set('silent-test', 'before');

                $saver->run();

                $this->assertSame([self::IMPORT_FLAGS], array_column($saver->stored, 'flags'));
                $this->assertSame('before', \AA::Contentcache()->get('silent-test'), 'storeItem() clears it itself');
                \AA::Contentcache()->clear_soft();
            }
        }

        public function test_setUpdateMode_unknown_refused(): void
        {
            $this->expectException(\InvalidArgumentException::class);
            (new RecordingSaver(new ArrayGrabber([]), null, self::SLICE))->setUpdateMode('insert');
        }

        public function test_importMode_dryRunCountsUnchanged(): void
        {
            $saver          = $this->importSaver([['known', '9.4'], ['unknown', '1']]);
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([1, 0], $saver->run(false));
            $this->assertSame(['new' => 1, 'updated' => 0, 'same' => 1, 'skipped' => 0, 'errors' => 0], $saver->counts());
            $this->assertCount(1, $saver->samples(), 'only what would be stored is shown');
        }

        public function test_importMode_validationFailsBeforeTheComparison(): void
        {
            $saver          = $this->importSaver([['known', '9.4']])->addValidate('{ifeq:{index:text...........1}:9.4:no:1}');
            $saver->current = self::storedItem3(['9.4']);

            $this->assertSame([0, 1], $saver->run());
            $this->assertSame(['new' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'errors' => 1], $saver->counts());
        }

        public function test_importMode_transformationInPlace_stored(): void
        {
            // it changed the item itself: which fields, the saver cannot tell
            $done  = new class extends \AA_Transformation {
                public function transform($field_id, $itemcontent, $silent = true): \AA_Value|bool|null
                {
                    return true;
                }
            };
            $saver          = $this->importSaver([['known', '9.4']], ['headline........' => $done]);
            $saver->current = self::storedItem3(['9.4']);

            $saver->run();

            $this->assertSame([self::ITEM3], $saver->storedIds());
        }

        public function test_unchanged_onlyInImportMode(): void
        {
            // a feed or a CSV import stores the item as ever
            $saver = new RecordingSaver(new ArrayGrabber($this->keyed(['known'])), null, self::SLICE, 'update/insert', '["relation........"]');
            $saver->existing = ['known' => self::ITEM3];
            $saver->current  = [self::ITEM3 => ['relation........' => ['known']]];

            $this->assertSame([1, 0], $saver->run());
            $this->assertSame([self::ITEM3], $saver->storedIds());
            $this->assertSame(0, $saver->counts()['same']);
        }

        public function test_unchanged_notForDirectFill(): void
        {
            // the grabber hands over the whole item: which fields it sets is not known
            $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(['known'])), null, self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();
            $saver->existing = ['known' => self::ITEM3];
            $saver->current  = [self::ITEM3 => ['relation........' => ['known']]];

            $saver->run();

            $this->assertSame([self::ITEM3], $saver->storedIds());
        }

        /** @return array<string, array{int, int, bool}> flag of the incoming value, flag stored, same -
         *  the numbers of FLAG_HTML (1), FLAG_FEED (2), FLAG_TEXT_STORED (64): a provider runs before
         *  the constants are loaded */
        public static function htmlFlags(): array
        {
            return [
                'plain to HTML'                      => [1, 64, false],
                'HTML to plain'                      => [0, 64 | 1, false],
                'HTML kept, other bits differ'       => [1, 64 | 1 | 2, true],
                'a number column reads back as HTML' => [0, 1, true],
            ];
        }

        #[DataProvider('htmlFlags')]
        public function test_importMode_htmlFlagCompared(int $incoming, int $stored, bool $same): void
        {
            $saver               = $this->importSaver([['known', '9.4']], flag: $incoming);
            $saver->current      = self::storedItem3(['9.4']);
            $saver->currentFlags = [self::ITEM3 => ['text...........1' => $stored]];

            $saver->run();

            $this->assertSame($same ? [] : [self::ITEM3], $saver->storedIds());
            $this->assertSame((int) $same, $saver->counts()['same']);
        }

        public function test_importMode_emptyValueAgainstNoneStored_stored(): void
        {
            // an empty value may be stored as a row of its own: not the same as no row
            $saver          = $this->importSaver([['known', '']]);
            $saver->current = self::storedItem3([]);

            $saver->run();

            $this->assertSame([self::ITEM3], $saver->storedIds());
        }

        /** @return array<string, array{string, bool}> incoming value of the number column field, same */
        public static function numberColumn(): array
        {
            return [
                'a whole number reads back as its text' => ['12', true],
                'a decimal is kept as a whole number'   => ['12.5', false],
            ];
        }

        /** the stored item as GetItemContent() reads it: item table field, text and number columns */
        #[DataProvider('numberColumn')]
        public function test_storedContent_readsTheMappedFieldsThroughGetItemContent(string $value, bool $same): void
        {
            $saver             = $this->importSaver([['known', $value]], ['publish_date....' => new \AA_Transformation_CopyField(['field2copy' => 'date'])], ['date' => '1704063600']);
            $saver->readStored = true;
            $queries           = [];
            RecordingDb::$answer = static function (string $sql) use (&$queries): array {
                $queries[] = $sql;
                $item      = pack_id(self::ITEM3);
                return match (true) {
                    str_contains($sql, 'FROM item ') => [['id' => $item, 'slice_id' => pack_id(self::SLICE), 'publish_date' => 1704063600]],
                    str_contains($sql, 'FROM content ') => [
                        ['item_id' => $item, 'field_id' => 'relation........', 'number' => 0, 'text' => 'known', 'flag' => FLAG_TEXT_STORED],
                        ['item_id' => $item, 'field_id' => 'text...........1', 'number' => 12, 'text' => null, 'flag' => 0],
                    ],
                    default => [],
                };
            };

            $saver->run();

            $this->assertSame((int) $same, $saver->counts()['same']);
            $this->assertSame($same ? [] : [self::ITEM3], $saver->storedIds());
            $reads = array_values(array_filter($queries, static fn(string $q): bool => str_contains($q, 'FROM item ') || str_contains($q, 'FROM content ')));
            $this->assertCount(2, $reads);
            $this->assertStringStartsWith('SELECT publish_date,id,slice_id FROM item ', $reads[0], 'only the mapped field of the item table');
            $this->assertStringContainsString("field_id IN ( 'relation........','text...........1' )", $reads[1], 'only the mapped fields');
        }

        // ------------------------------------------------------------ pairs of an import dry run

        /** @return list<string> the why of each pair */
        private static function whys(RecordingSaver $saver): array
        {
            return array_column($saver->pairs(), 'why');
        }

        public function test_pairs_dryRun_keepsSourceAndResultOfTheFirstItems(): void
        {
            $this->slice->setFields(new FakeFields(self::SLICE, [$this->field('text...........2', ['input_insert_func' => 'pwd:'])]));
            $rows  = array_map(static fn(int $n): array => ["k$n", "v$n"], range(1, 7));
            $saver = $this->importSaver($rows, ['text...........2' => new \AA_Transformation_CopyField(['field2copy' => 'val'])])->setPasswordColumns(['val']);

            $this->assertSame([7, 0], $saver->run(false));

            $this->assertCount(Saver::SAMPLES_KEPT, $saver->pairs(100));
            $this->assertCount(2, $saver->pairs(2));
            $this->assertSame([
                // the id the test gives each item is a field of the source too
                // the column copied into the password (setPasswordColumns()) is shown masked
                'source' => ['unpacked_id.....' => sprintf('%032x', 1), 'key' => 'k1', 'val' => '***', 'relation........' => ''],
                'names'  => ['id..............', 'unpacked_id.....', 'key', 'val', 'relation........'],
                'result' => ['relation........' => ['k1'], 'text...........1' => ['v1']],
                'why'    => '',
            ], $saver->pairs()[0], 'the protected field of the slice is no result, though the slice is set to the item later');
            $this->assertSame(['k1', 'k2', 'k3', 'k4', 'k5'], array_map(static fn(array $p): string => $p['source']['key'], $saver->pairs()));
            $this->assertNotFalse(json_encode($saver->pairs()));
        }

        public function test_pairs_skippedItem_hasItsResultAndSaysWhy(): void
        {
            // found, but the mode only inserts; not found, but the mode only updates
            foreach (['insert' => ['SKIPPED', ''], 'update' => ['', 'SKIPPED']] as $mode => $whys) {
                $saver = (new RecordingSaver(new ArrayGrabber($this->keyed(['known', 'unknown'])), null, self::SLICE, $mode, '["relation........"]'))->setImportMode();
                $saver->existing = ['known' => self::ITEM3];

                $saver->run(false);

                $this->assertSame($whys, self::whys($saver), $mode);
                $this->assertSame([['known'], ['unknown']], array_map(static fn(array $p): array => $p['result']['relation........'], $saver->pairs()), $mode);
            }
        }

        public function test_pairs_unchangedItem_hasItsResultAndSaysSame(): void
        {
            $saver          = $this->importSaver([['known', '9.4'], ['unknown', '1']]);
            $saver->current = self::storedItem3(['9.4']);

            $saver->run(false);

            $this->assertSame(['SAME', ''], self::whys($saver));
            $this->assertSame(['relation........' => ['known'], 'text...........1' => ['9.4']], $saver->pairs()[0]['result'], 'a dry run after the import still shows what it would make');
            $this->assertCount(1, $saver->samples(), 'samples() as before: only what would be stored');
        }

        public function test_pairs_emptyKey_saysWhy(): void
        {
            $saver = $this->territorySaver(['CZ0100', 'CZ9999']);

            $saver->run(false);

            $this->assertSame(['', 'EMPTY_KEY'], self::whys($saver));
            $this->assertSame([''], $saver->pairs()[1]['result']['relation........']);
            $this->assertSame('CZ9999', $saver->pairs()[1]['source']['geo']);
        }

        public function test_pairs_failedItem_saysItsErrorCode(): void
        {
            $saver = $this->importSaver([['a', '1'], ['b', '2']])->addValidate('{ifeq:{index:text...........1}:2:no:1}');

            $this->assertSame([1, 1], $saver->run(false));

            $this->assertSame(['', 'VALIDATE'], self::whys($saver));
            $this->assertSame(['2'], $saver->pairs()[1]['result']['text...........1'] ?? null);
        }

        public function test_pairs_storingRun_keepsNone(): void
        {
            $saver = $this->importSaver([['a', '1'], ['b', '2']]);

            $this->assertSame([2, 0], $saver->run());

            $this->assertSame([], $saver->pairs());
        }

        public function test_pairs_clearIds_dropsThem(): void
        {
            $saver = $this->importSaver([['a', '1']]);
            $saver->run(false);
            $this->assertCount(1, $saver->pairs());

            $saver->clear_ids();

            $this->assertSame([], $saver->pairs());
        }

        public function test_pairs_outsideImportMode_keepsNone(): void
        {
            $saver = new RecordingSaver(new ArrayGrabber($this->items(2)), null, self::SLICE);

            $this->expectOutputRegex('/finish - 2 OK/');
            $saver->run(false);
            $this->assertSame([], $saver->pairs());
        }

        public function test_pairs_secretLikeSourceField_showsTheNameNotTheValue(): void
        {
            $saver = $this->importSaver([['a', '1']], extra: ['api_token' => 't', 'Password' => 'p', 'author' => 'Novák', 'password........' => 'p', 'geo' => 'CZ']);

            $saver->run(false);

            $source = $saver->pairs()[0]['source'];
            $this->assertSame(['api_token' => '***', 'Password' => '***', 'author' => 'Novák', 'geo' => 'CZ'], array_intersect_key($source, array_flip(['api_token', 'Password', 'author', 'geo'])), 'an author is no secret');
            $this->assertArrayNotHasKey('password........', $source, 'a protected field of the slice');
        }

        public function test_pairs_sourceValue_isRedactedAndCut(): void
        {
            $extra = ['long' => str_repeat('é', 500)];
            for ($f = 0; $f < 60; $f++) {
                $extra["extra$f"] = 'x';
            }
            // the secret ends past SAMPLE_CHARS: masked before the value is cut
            $saver = $this->importSaver([['a', str_repeat('x', 190) . 'apikey=sekret4242424242']], extra: $extra)
                ->setRedact(static fn(string $text): string => str_replace('sekret4242424242', '***', $text));

            $saver->run(false);

            $source = $saver->pairs()[0]['source'];
            $this->assertSame(str_repeat('x', 190) . 'apikey=***', $source['val']);
            $this->assertSame(Saver::SAMPLE_CHARS, mb_strlen($source['long']));
            $this->assertCount(Saver::SAMPLE_FIELDS, $source);
            $this->assertSame(str_repeat('x', 190) . 'apikey=***', $saver->pairs()[0]['result']['text...........1'][0] ?? null, 'the result is masked too');
        }

        public function test_pairs_longOrAlteredSourceName_isLeftOut(): void
        {
            $whole = str_repeat('n', 40);
            $saver = $this->importSaver([['a', '1']], extra: [
                $whole                => 'kept whole',
                str_repeat('l', 256)  => 'too long',
                "tab\tname"           => 'control character',
                "bad\xffname"         => 'invalid UTF-8',
                'col sekret42'        => 'masked',
            ])->setRedact(static fn(string $text): string => str_replace('sekret42', '***', $text));

            $saver->run(false);

            $this->assertSame(['unpacked_id.....', 'key', 'val', $whole, 'relation........'], array_keys($saver->pairs()[0]['source']), 'an {index:…} of the name must find the field');
        }

        public function test_pairs_contextFields_areLeftOut(): void
        {
            $saver = $this->importSaver([['a', '1']], extra: ['territory' => 'T', 'geo' => 'CZ'])->setContext(['territory' => 'T']);

            $saver->run(false);

            $this->assertSame(['unpacked_id.....', 'key', 'val', 'geo', 'relation........'], array_keys($saver->pairs()[0]['source']));
            $this->assertSame(['id..............', 'unpacked_id.....', 'key', 'val', 'geo', 'relation........'], $saver->pairs()[0]['names']);
        }

        /** a column the mapping copies is not a typo just because the preview leaves it out */
        public function test_pairs_names_holdTheFieldsTheSourceLeavesOut(): void
        {
            $extra = ['api_token' => 't', 'col sekret42' => 'masked name', str_repeat('l', 256) => 'too long'];
            for ($f = 0; $f < Saver::PAIR_NAMES; $f++) {
                $extra["extra$f"] = 'x';
            }
            $saver = $this->importSaver([['a', '1']], extra: $extra)->setRedact(static fn(string $text): string => str_replace('sekret42', '***', $text));

            $saver->run(false);

            $pair = $saver->pairs()[0];
            $this->assertCount(Saver::SAMPLE_FIELDS, $pair['source']);
            $this->assertArrayNotHasKey('col sekret42', $pair['source']);
            $this->assertCount(Saver::PAIR_NAMES, $pair['names']);
            $this->assertSame(['id..............', 'unpacked_id.....', 'key', 'val', 'api_token', 'extra0'], array_slice($pair['names'], 0, 6), 'a name masking or shortening would change is left out');
            $this->assertNotFalse(json_encode($saver->pairs()));
        }

        public function test_pairs_numericColumnName_kept(): void
        {
            $saver = $this->importSaver([['a', '1']], extra: ['2024' => '5']);

            $saver->run(false);

            $this->assertSame('5', $saver->pairs()[0]['source']['2024'] ?? null);
        }

        public function test_pairs_directFill_sourceBeforeTheTransformations(): void
        {
            // the grabber's item is the source and the transformations change it
            $items = [$this->sourceItem(self::ITEM1, ['relation........' => 'a', 'headline........' => 'as read'])];
            $t13s  = ['headline........' => new \AA_Transformation_Value(['new_flag' => 'u', 'new_content' => 'mapped'])];
            $saver = (new RecordingSaver(new ArrayGrabber($items), $t13s, self::SLICE, 'update/insert', '["relation........"]'))->setImportMode();

            $saver->run(false);

            $this->assertSame('as read', $saver->pairs()[0]['source']['headline........']);
            $this->assertSame(['mapped'], $saver->pairs()[0]['result']['headline........']);
        }

        // ------------------------------------------------------------ passwords of readers

        /**
         * An import of the column "Kennwort" - a name no pattern takes for a secret's - into the password of a
         * reader, hashed by its insert function; the first item is the reader ITEM3 the key finds.
         * @param list<string> $passwords one item each
         * @param array<string, \AA_Transformation> $more transformations of other fields
         */
        private function passwordSaver(array $passwords, string $mode = 'update/insert', ?\AA_Transformation $key = null, array $more = []): RecordingSaver
        {
            $this->slice->setFields(new FakeFields(self::SLICE, [
                $this->field('relation........'),
                $this->field('password........', ['input_insert_func' => 'pwd:']),
                $this->field('headline........'),
            ]));
            $items = [];
            foreach ($passwords as $i => $password) {
                $items[] = $this->sourceItem(sprintf('%032x', $i + 1), ['key' => ($i === 0) ? 'known' : "k$i", 'Kennwort' => $password]);
            }
            $grabber = new class ($items) extends ArrayGrabber {
                public function isDirectfill(): bool
                {
                    return false;
                }
            };
            $t13s  = [
                'relation........' => $key ?? new \AA_Transformation_CopyField(['field2copy' => 'key']),
                'password........' => new \AA_Transformation_CopyField(['field2copy' => 'Kennwort']),
            ] + $more;
            $saver = (new RecordingSaver($grabber, $t13s, self::SLICE, $mode, '["relation........"]'))->setImportMode()->setPasswords()->setPasswordColumns(['Kennwort']);
            $saver->existing = ['known' => self::ITEM3];
            return $saver;
        }

        /** @return iterable<string, array{string}> */
        public static function passwords(): iterable
        {
            yield 'plain'             => ['heslo'];
            yield 'with a colon'      => ['tajne:heslo'];
            yield 'like a URL'        => ['https://heslo'];
        }

        /** the insert function of the field hashes the password whole, without a warning */
        #[DataProvider('passwords')]
        public function test_password_column_isHashedOnStore(string $password): void
        {
            $saver = $this->passwordSaver([$password]);

            $this->assertSame([1, 0], $saver->run());

            $stored = $saver->stored[0]['content'];
            $this->assertSame([\ParamImplode(['AA_PASSWD', $password])], $stored->getValuesArray('password........'), 'as a form passes a new password');
            $writer = new class (self::SLICE) extends \AA_Field_Writer {
                /** @var list<string> */
                public array $values = [];

                public function addContentRow(string $item_id, string $field_id, bool $text_stored, $value, int $order, int $flag): void
                {
                    $this->values[] = (string) $value;
                }
            };
            set_error_handler(static function (int $no, string $msg): bool {
                throw new \ErrorException($msg, 0, $no);
            }, E_WARNING | E_NOTICE);
            try {
                \AA_Inserter::factoryByField($this->slice->getField('password........'))->executeMulti($writer, self::ITEM3, $stored->getAaValue('password........'));
            } finally {
                restore_error_handler();
            }
            $this->assertCount(1, $writer->values);
            $this->assertTrue(password_verify($password, $writer->values[0]), 'the hash of the password itself');
        }

        public function test_password_neverInPairsSamplesOrErrors(): void
        {
            $saver = $this->passwordSaver(['sekret-heslo-1', 'AA_PASSWD:sekret-heslo-2', 'sekret-heslo-3']);
            $saver->existing = [];

            $saver->run(false);

            $this->assertSame('***', $saver->pairs()[0]['source']['Kennwort'], 'the column the password is copied from');
            $this->assertSame(['***'], $saver->pairs()[0]['result']['password........']);
            $this->assertSame(['***'], $saver->samples()[0]['password........']);
            $this->assertSame(['PASSWORD'], array_column($saver->errors(), 'code'));
            $shown = json_encode([$saver->pairs(), $saver->samples(), $saver->errors(), $saver->emptyKeySamples()], JSON_THROW_ON_ERROR) . $saver->report(2, 'plain');
            $this->assertStringNotContainsString('sekret', $shown);

            // a key that came out empty shows what it read - not the password
            $empty = $this->passwordSaver(['sekret-heslo-4'], key: new \AA_Transformation_Value(['new_flag' => 'u', 'new_content' => '{ifset:{index:nic}:{index:Kennwort}}']));
            $empty->run();
            $this->assertSame(1, $empty->emptyKeys());
            $this->assertSame('***', $empty->emptyKeySamples()[0]['Kennwort'] ?? null);
        }

        /** @return iterable<string, array{string}> */
        public static function internalPasswordForms(): iterable
        {
            yield 'to be hashed, the copy filled' => ['AA_PASSWD:heslo'];
            yield 'a hash stored as it is'        => ['AA_PASSWD_CRYPTED:$2y$10$abcdefghijklmnopqrstuv'];
            yield 'the bare constant'             => ['AA_PASSWD_CRYPTED'];
        }

        /** the data would set any hash, or a copy of the password - an error of the item, nothing stored */
        #[DataProvider('internalPasswordForms')]
        public function test_password_cryptedPrefixInData_isAnItemError(string $value): void
        {
            $saver = $this->passwordSaver([$value, 'heslo']);

            $this->assertSame([1, 1], $saver->run());

            $this->assertCount(1, $saver->stored);
            $this->assertSame('k1', $saver->stored[0]['content']->getValue('relation........'));
            $this->assertSame(['AA_PASSWD:heslo'], $saver->stored[0]['content']->getValuesArray('password........'));
            $this->assertSame(['new' => 1, 'errors' => 1], array_intersect_key($saver->counts(), ['new' => 0, 'errors' => 0]));
            $this->assertSame('PASSWORD', $saver->errors()[0]['code']);
            $this->assertStringContainsString('password........', $saver->errors()[0]['msg']);

            $dry = $this->passwordSaver([$value]);
            $dry->run(false);
            $this->assertSame(['PASSWORD'], self::whys($dry));
        }

        /** an empty cell would store the hash of an empty password - the reader keeps his */
        public function test_password_emptyCell_keepsTheStoredPassword(): void
        {
            $saver = $this->passwordSaver(['', ' ']);

            $this->assertSame([2, 0], $saver->run());

            foreach ($saver->stored as $stored) {
                $this->assertArrayNotHasKey('password........', $stored['content']->getContent());
            }
        }

        /** "add" adds what an item lacks: a reader with a password keeps it, one without gets one */
        public function test_password_addMode_keepsAStoredPassword(): void
        {
            $saver = $this->passwordSaver(['heslo'])->setUpdateMode('add');
            $saver->current = [self::ITEM3 => ['relation........' => ['known'], 'password........' => ['$2y$10$abcdefghijklmnopqrstuv']]];

            $saver->run();

            $this->assertSame(1, $saver->counts()['same']);
            $this->assertSame([], $saver->stored);

            $saver = $this->passwordSaver(['heslo'])->setUpdateMode('add');
            $saver->current = [self::ITEM3 => ['relation........' => ['known']]];
            $saver->run();
            $this->assertSame(['AA_PASSWD:heslo'], $saver->stored[0]['content']->getValuesArray('password........'));
        }

        /** a dry run tells nothing about whether a password is the one stored - else it would test guesses
         *  against the readers' hashes, as often as one likes and with no login throttle */
        public function test_dryRun_passwordMatchOrNot_sameOutcome(): void
        {
            $hash     = password_hash('tajne:heslo', PASSWORD_BCRYPT, ['cost' => 4]);
            $outcomes = [];
            foreach (['tajne:heslo', 'jine'] as $guess) {
                foreach (['update', 'update_filled'] as $mode) {
                    $saver = $this->passwordSaver([$guess])->setUpdateMode($mode);
                    $saver->current = [self::ITEM3 => ['relation........' => ['known'], 'password........' => [$hash]]];
                    $saver->run(false);
                    $this->assertSame([], $saver->stored);
                    $outcomes[$mode][$guess] = [$saver->counts(), $saver->errors(), array_column($saver->pairs(), 'why')];
                }
            }
            foreach ($outcomes as $mode => $byGuess) {
                $this->assertSame($byGuess['jine'], $byGuess['tajne:heslo'], $mode);
            }
        }

        /** the stored hash is of the very password: no change, and the password is not hashed anew - an
         *  import run again finds its readers as they are */
        public function test_password_sameAsStored_isNoChange(): void
        {
            $hash = password_hash('tajne:heslo', PASSWORD_BCRYPT, ['cost' => 4]);
            foreach (['update', 'update_filled'] as $mode) {
                $saver = $this->passwordSaver(['tajne:heslo'])->setUpdateMode($mode);
                $saver->current = [self::ITEM3 => ['relation........' => ['known'], 'password........' => [$hash]]];

                $saver->run();

                $this->assertSame(['updated' => 0, 'same' => 1], array_intersect_key($saver->counts(), ['updated' => 0, 'same' => 0]), $mode);
                $this->assertSame([], $saver->stored, $mode);
            }

            // another password is a change; the same one beside another change is not stored again
            $saver = $this->passwordSaver(['jine']);
            $saver->current = [self::ITEM3 => ['relation........' => ['known'], 'password........' => [$hash]]];
            $saver->run();
            $this->assertSame(['AA_PASSWD:jine'], $saver->stored[0]['content']->getValuesArray('password........'));

            $saver = $this->passwordSaver(['tajne:heslo'], more: ['headline........' => new \AA_Transformation_CopyField(['field2copy' => 'key'])]);
            $saver->current = [self::ITEM3 => ['relation........' => ['known'], 'password........' => [$hash], 'headline........' => ['old title']]];
            $saver->run();
            $this->assertSame(1, $saver->counts()['updated']);
            $this->assertArrayNotHasKey('password........', $saver->stored[0]['content']->getContent());
        }

        /** a column called as the password field (an export of the slice) is offered by its name, its value never shown */
        public function test_password_allowedUser_offeredAndNotHidden(): void
        {
            $this->slice->setFields(new FakeFields(self::SLICE, [$this->field('password........', ['input_insert_func' => 'pwd:'])]));
            $saver = $this->importSaver([['a', '1']], extra: ['password........' => 'sekret']);

            $saver->run(false);
            $this->assertArrayNotHasKey('password........', $saver->pairs()[0]['source'], 'to whoever may not import passwords');

            $saver = $this->importSaver([['a', '1']], extra: ['password........' => 'sekret']);
            $saver->setPasswords()->run(false);
            $this->assertSame('***', $saver->pairs()[0]['source']['password........']);
            $this->assertStringNotContainsString('sekret', json_encode($saver->pairs(), JSON_THROW_ON_ERROR) . json_encode($saver->samples(), JSON_THROW_ON_ERROR));
        }
    }
}
