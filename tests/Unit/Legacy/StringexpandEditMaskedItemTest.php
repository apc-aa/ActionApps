<?php

declare(strict_types=1);

/**
 * {edit}, {editfull}, {live} and {editable} of an item given by its id: an item of a slice whose reading password the
 * request does not know is read with an error text in place of every value. A control made of it would
 * save that text over the real value, so no control is made.
 */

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

    use AA_Credentials;
    use AA_Slice;
    use AA_Stringexpand_Edit;
    use AA_Stringexpand_Editable;
    use AA_Stringexpand_Live;
    use Closure;
    use PHPUnit\Framework\TestCase;
    use Tests\Unit\Legacy\Fixtures\RecordingDb;

    final class StringexpandEditMaskedItemTest extends TestCase
    {
        private const CLOSED = '6c6c6c6c6c6c6c6c6c6c6c6c6c6c6c61';
        private const OPEN   = '6d6d6d6d6d6d6d6d6d6d6d6d6d6d6d61';
        private const ITEM   = '0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a01';

        /** the slice the stored item is in */
        private static string $slice_of_item = self::CLOSED;

        /** @var list<string> fields a control was to be made for */
        public static array $fields_asked = [];

        /** @var list<AA_Slice> */
        private static array $slices = [];

        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/fixtures/store_fixtures.php';    // the legacy boot, no DB
        }

        protected function setUp(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [new RecordingDb()];
            RecordingDb::$answer = static fn(string $sql): array => self::answer($sql);
            self::$fields_asked  = [];
            self::$slices        = [self::slice(self::CLOSED, AA_Credentials::encrypt('secret')), self::slice(self::OPEN, null)];
        }

        protected function tearDown(): void
        {
            RecordingDb::reset();
            $GLOBALS['spareDBs'] = [];
            \AA_Items::singleton()->doInvalidate();   // {editable} reads the item through the items of the request
            foreach (self::$slices as $slice) {
                $slice::forget($slice->getId());
            }
            // the singleton outlives the test
            Closure::bind(function (): void {
                $this->_pwd = [];
            }, AA_Credentials::singleton(), AA_Credentials::class)();
        }

        public function test_edit_itemOfAClosedSlice_noControl(): void
        {
            self::$slice_of_item = self::CLOSED;

            self::assertSame('', (new AA_Stringexpand_Edit([]))->expand(self::ITEM, 'headline........'));
            self::assertSame('', (new AA_Stringexpand_Live([]))->expand(self::ITEM, 'headline........'));
            self::assertSame('', (new AA_Stringexpand_Editable([]))->expand(self::ITEM, 'headline........'));
            self::assertSame([], self::$fields_asked, 'the item holds error texts - nothing to edit');
        }

        public function test_edit_readingPasswordKnown_controlIsMade(): void
        {
            self::$slice_of_item = self::CLOSED;
            AA_Credentials::singleton()->loadFromSlice(self::CLOSED);

            (new AA_Stringexpand_Edit([]))->expand(self::ITEM, 'headline........');
            (new AA_Stringexpand_Editable([]))->expand(self::ITEM, 'headline........');

            self::assertSame(['headline........', 'headline........'], self::$fields_asked);
        }

        public function test_edit_sliceWithoutPassword_controlIsMade(): void
        {
            self::$slice_of_item = self::OPEN;

            (new AA_Stringexpand_Edit([]))->expand(self::ITEM, 'headline........');
            (new AA_Stringexpand_Editable([]))->expand(self::ITEM, 'headline........');

            self::assertSame(['headline........', 'headline........'], self::$fields_asked);
        }

        /** the stored item and its one content row */
        private static function answer(string $sql): array
        {
            if (preg_match('/^SELECT (.+?) FROM item WHERE/', $sql, $m)) {
                $row = ['id' => pack_id(self::ITEM), 'slice_id' => pack_id(self::$slice_of_item), 'short_id' => 21, 'publish_date' => '1700000000'] + array_fill_keys(\AA::Metabase()->getColumnNames('item'), '1');
                return [($m[1] === '*') ? $row : array_intersect_key($row, array_flip(explode(',', $m[1])))];
            }
            if (str_starts_with($sql, 'SELECT * FROM content WHERE')) {
                return [['item_id' => pack_id(self::ITEM), 'field_id' => 'headline........', 'number' => 0, 'text' => 'Brno', 'flag' => FLAG_TEXT_STORED]];
            }
            return [];
        }

        /** a slice with the reading password $crypted, where AA_Slice::getModule() finds it; it notes the fields asked for */
        private static function slice(string $id, ?string $crypted): AA_Slice
        {
            return new class ($id, $crypted) extends AA_Slice {
                public function __construct(string $id, private ?string $crypted)
                {
                    // no parent::__construct() - it would load the slice from the database
                    $this->module_id          = $id;
                    \AA_Module::$_modules[$id] = $this;
                }

                public static function forget(string $id): void
                {
                    unset(\AA_Module::$_modules[$id]);
                }

                public function getId(): string
                {
                    return $this->module_id;
                }

                public function getProperty($prop)
                {
                    return ($prop === 'reading_password') ? $this->crypted : null;
                }

                public function getField($field_id): ?\AA_Field
                {
                    StringexpandEditMaskedItemTest::$fields_asked[] = $field_id;
                    return null;   // no control - the test only asks whether one was to be made
                }
            };
        }
    }
}
