<?php

declare(strict_types=1);

// include/itemfunc.php needs the constants include/config.php normally provides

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

namespace Tests\Unit\Legacy {

    use AA_Field;
    use AA_Field_Writer;
    use AA_Inserter_Fil;
    use AA_Inserter_Seq;
    use AA_Logentry_Iu;
    use AA_Slice;
    use AA_Value;
    use ItemContent;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\FakeFields;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * The third parameter of ItemContent::storeItem(), the context, is read in two places only, both
     * asking for 'feed': the seq inserter (a fed item takes no number from its source) and the file
     * inserter (a fed file is a link, not an upload). Any other context stores as '' does and only
     * shows in the ITEM_NEW / ITEM_UPD log row - so a caller may mark its stores with one of its own.
     */
    final class StoreItemContextTest extends TestCase
    {
        private const SLICE   = '11111111111111111111111111111111';
        private const ITEM    = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        private const CONTEXT = 'import:0123456789abcdef0123456789abcdef';

        private static FakeSlice $slice;

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';
            self::$slice = new FakeSlice(self::SLICE);
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            $GLOBALS['err']      = [];
        }

        protected function tearDown(): void
        {
            $GLOBALS['spareDBs'] = [];
            $GLOBALS['err']      = [];
        }

        public function test_seqPrepare_otherContext_asEmpty(): void
        {
            foreach (['insert', 'update', 'add'] as $mode) {
                $plain  = self::seqContent();
                $marked = self::seqContent();

                self::assertSame(
                    AA_Inserter_Seq::prepare($plain, self::ITEM, $mode, ['number.........1'], ''),
                    AA_Inserter_Seq::prepare($marked, self::ITEM, $mode, ['number.........1'], self::CONTEXT),
                    $mode,
                );
                self::assertSame($plain->getValue('number.........1'), $marked->getValue('number.........1'), $mode);
            }
            self::assertSame(0, RecordingDb::count('SELECT'), 'a filled number is kept without reading the item');
        }

        public function test_fileInserter_otherContext_uploadsAsEmpty(): void
        {
            $uploads = [];
            foreach (['' => 'plain', self::CONTEXT => 'marked', 'feed' => 'fed'] as $context => $label) {
                $inserter = new class extends AA_Inserter_Fil {
                    public int $uploads = 0;

                    protected function uploadFile(array $up_file, $item_id, ?AA_Slice $slice, $fid): false|string
                    {
                        $this->uploads++;
                        return false;
                    }
                };
                $field = new AA_Field(['id' => 'file............', 'text_stored' => 1, 'in_item_tbl' => '', 'input_show_func' => 'fil', 'input_insert_func' => 'fil', 'content_edit' => 0, 'html_default' => 0, 'multiple' => 0]);
                self::$slice->setFields(new FakeFields(self::SLICE, [$field]));
                $inserter->setField($field);
                $upload = 'AA_UPLOAD:' . serialize(['name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/nonexistent', 'error' => 0, 'size' => 1]);

                $inserter->execute(new AA_Field_Writer(self::SLICE, (string) $context), self::ITEM, $upload);

                $uploads[$label] = $inserter->uploads;
            }
            self::assertSame(['plain' => 1, 'marked' => 1, 'fed' => 0], $uploads);
        }

        /** the log row of a store keeps the context: a caller finds its stores by it */
        public function test_logRow_carriesTheContext(): void
        {
            $params = (new AA_Logentry_Iu(['mode' => 'update/insert', 'flags' => '1-1--', 'context' => self::CONTEXT]))->serializeToString();

            self::assertStringEndsWith(':import#:0123456789abcdef0123456789abcdef', $params);
            self::assertLessThanOrEqual(AA_Logentry_Iu::PARAMS_MAX, strlen($params));
        }

        private static function seqContent(): ItemContent
        {
            $content = new ItemContent();
            $content->setAaValue('number.........1', new AA_Value('7', 0));
            return $content;
        }
    }
}
