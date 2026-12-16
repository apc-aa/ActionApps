<?php

declare(strict_types=1);

// The store path (locsess, searchlib) needs the constants include/config.php normally provides.
// Safe test values, defined before the first legacy class loads.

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

    use AA;
    use AA_Field;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\FakeFields;
    use Tests\Unit\Legacy\Fixtures\FakeSlice;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    /**
     * {newitem:<template id>:<slice>/<field>:copy} - when no item was made from the template (it is not in
     * the database, not in a related slice, the store failed), the items related to the template must not
     * be copied: their copies would point to nothing. A RecordingDb handle is the only database; it finds
     * no template item.
     *
     * Each test in its own process: the store fixtures load include/locsess.php.
     */
    #[RunTestsInSeparateProcesses]
    final class StringexpandNewitemTest extends TestCase
    {
        private const SLICE    = '5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a';
        private const TEMPLATE = '1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a';

        /** @var list<string> warnings raised in include/stringexpand.php */
        private array $warnings = [];

        protected function setUp(): void
        {
            // not in setUpBeforeClass(): that one runs in the parent process as well; the warnings are
            // locsess.php missing the web request and config of a real install
            set_error_handler(static fn() => true, E_WARNING | E_DEPRECATED);
            try {
                require_once __DIR__ . '/fixtures/store_fixtures.php';
            } finally {
                restore_error_handler();
            }
            $slice = new FakeSlice(self::SLICE);
            $slice->setFields(new FakeFields(self::SLICE, ['relation.......1' => new AA_Field([
                'id'                => 'relation.......1',
                'text_stored'       => 1,
                'in_item_tbl'       => '',
                'input_show_func'   => 'fld',
                'input_insert_func' => 'qte',
                'input_validate'    => '',
                'multiple'          => 0,
                'content_edit'      => 0,
                'slice_id'          => pack_id(self::SLICE),
            ])]));
            RecordingDb::reset();
            $GLOBALS['spareDBs']       = [new RecordingDb(), new RecordingDb()];
            $GLOBALS['permission_uid'] = '';
            $GLOBALS['permission_to']  = ['aa' => [AA_ID => ''], 'slice' => [self::SLICE => PS_EDIT_ALL_ITEMS]];
            AA::$slice_id              = self::SLICE;
            // the search code warns about globals of a view; only warnings of the command count here
            set_error_handler(function (int $no, string $text, string $file, int $line): bool {
                if (str_ends_with($file, 'include/stringexpand.php')) {
                    $this->warnings[] = "$text (line $line)";
                }
                return true;
            });
        }

        protected function tearDown(): void
        {
            restore_error_handler();
            $GLOBALS['spareDBs'] = [];
            RecordingDb::reset();
        }

        public function test_expand_noTemplateItem_copiesNothing(): void
        {
            $out = (new \AA_Stringexpand_Newitem([]))->expand(self::TEMPLATE, self::SLICE . '/relation.......1', 'copy');

            self::assertSame('', $out);
            self::assertSame([], array_values(array_filter(RecordingDb::$log, static fn(string $sql): bool => str_contains($sql, "'relation.......1'"))), 'no search for the items to copy');
            self::assertSame([], $this->warnings);
        }
    }
}
